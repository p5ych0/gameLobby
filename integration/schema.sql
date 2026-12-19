-- One baseline for a new, isolated test database. This is not a migration.
CREATE TABLE integration_guard (run_id text PRIMARY KEY, database_name text NOT NULL);
CREATE SEQUENCE history_sequence;

CREATE TABLE catalog_records (
    kind text NOT NULL,
    id text NOT NULL,
    revision bigint NOT NULL DEFAULT 0 CHECK (revision >= 0),
    room_id text,
    engine_id text,
    instance_id text,
    document text NOT NULL,
    status text GENERATED ALWAYS AS (document::json->>'status') STORED,
    accepting boolean GENERATED ALWAYS AS ((document::json->>'accepting')::boolean) STORED,
    profile_id text GENERATED ALWAYS AS (document::json #>> '{terms,spec,profile}') STORED,
    room_public boolean GENERATED ALWAYS AS (document::json #>> '{policy,visibility}' = 'public') STORED,
    room_owner text GENERATED ALWAYS AS (document::json->>'owner') STORED,
    PRIMARY KEY (kind, id)
);
CREATE UNIQUE INDEX one_engine_placement ON catalog_records (engine_id, instance_id) WHERE kind = 'item';
CREATE INDEX room_items ON catalog_records (room_id, id COLLATE "C") WHERE kind = 'item';
CREATE INDEX visible_items ON catalog_records (id COLLATE "C")
    WHERE kind = 'item' AND status <> 'removed';
CREATE INDEX engine_items ON catalog_records (engine_id, id COLLATE "C")
    WHERE kind = 'item' AND status <> 'removed';
CREATE INDEX profile_items ON catalog_records (profile_id, id COLLATE "C")
    WHERE kind = 'item' AND status <> 'removed';
CREATE INDEX lobby_rooms ON catalog_records ((document::json->>'lobby'), id COLLATE "C") WHERE kind = 'room';
CREATE INDEX rooms_by_id ON catalog_records (id COLLATE "C") WHERE kind = 'room';
CREATE INDEX public_rooms ON catalog_records (id COLLATE "C") WHERE kind = 'room' AND room_public;
CREATE INDEX owned_rooms ON catalog_records (room_owner, id COLLATE "C") WHERE kind = 'room';
-- A profile implies an engine and kind. Independent estimates can hide the early-stop plan.
CREATE STATISTICS catalogue_filters (mcv, dependencies) ON kind, status, engine_id, profile_id FROM catalog_records;

-- A guest can have many obsolete invitations. Keep the last unrevoked deadline
-- per room and recipient so an index range excludes every expired grant.
CREATE TABLE room_grants (
    room_id text NOT NULL,
    recipient text NOT NULL,
    expires_at bigint NOT NULL,
    PRIMARY KEY (room_id, recipient)
);
CREATE INDEX current_grants ON room_grants (recipient, expires_at) INCLUDE (room_id);

CREATE FUNCTION project_grants() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN
        DELETE FROM room_grants WHERE room_id = OLD.id;
    END IF;
    IF TG_OP <> 'DELETE' THEN
        INSERT INTO room_grants (room_id, recipient, expires_at)
        SELECT NEW.id, invite->>'recipient', max((invite->>'expiresAt')::bigint)
        FROM json_array_elements(NEW.document::json->'invitations') AS invite
        WHERE NOT (invite->>'revoked')::boolean
        GROUP BY invite->>'recipient';
    END IF;
    RETURN NULL;
END;
$$;
CREATE TRIGGER refresh_grants AFTER INSERT OR UPDATE OF document ON catalog_records
    FOR EACH ROW WHEN (NEW.kind = 'room') EXECUTE FUNCTION project_grants();
CREATE TRIGGER clear_grants AFTER DELETE ON catalog_records
    FOR EACH ROW WHEN (OLD.kind = 'room') EXECUTE FUNCTION project_grants();

CREATE TABLE player_records (
    kind text NOT NULL,
    id text NOT NULL,
    document text NOT NULL,
    engine_id text,
    instance_id text,
    player_id text,
    participation_id text,
    seat_id text,
    role text,
    state text,
    match_id text,
    PRIMARY KEY (kind, id),
    CHECK (kind <> 'account' OR ((document::json->>'available')::bigint >= 0
        AND (document::json->>'reserved_play')::bigint >= 0 AND (document::json->>'reserved_withdrawal')::bigint >= 0))
);
CREATE UNIQUE INDEX one_open_participation ON player_records (engine_id, instance_id, participation_id)
    WHERE kind = 'reserve' AND state IN ('held', 'active');
CREATE UNIQUE INDEX one_open_role ON player_records (engine_id, instance_id, player_id, role)
    WHERE kind = 'reserve' AND state IN ('held', 'active');
CREATE UNIQUE INDEX one_open_reserved_seat ON player_records (engine_id, instance_id, seat_id)
    WHERE kind = 'reserve' AND state IN ('held', 'active') AND seat_id IS NOT NULL;
CREATE UNIQUE INDEX one_match_result ON player_records (engine_id, match_id) WHERE kind = 'settlement';
CREATE UNIQUE INDEX one_game_history ON player_records (engine_id, match_id, player_id) WHERE kind = 'game';

CREATE TABLE player_history (
    kind text NOT NULL,
    id text NOT NULL,
    player_id text NOT NULL,
    occurred_at bigint NOT NULL,
    sequence_no bigint NOT NULL,
    event_type text NOT NULL,
    engine_id text,
    match_id text,
    profile text,
    asset_id text,
    document text NOT NULL,
    PRIMARY KEY (kind, player_id, occurred_at, sequence_no),
    FOREIGN KEY (kind, id) REFERENCES player_records(kind, id)
);
CREATE INDEX history_match ON player_history (kind, player_id, engine_id, match_id, occurred_at, sequence_no);
CREATE INDEX history_postings ON player_history (player_id, sequence_no, occurred_at)
    WHERE kind = 'journal';
CREATE INDEX active_reserves ON player_records (engine_id, match_id, participation_id)
    WHERE kind = 'reserve' AND state = 'active';
CREATE INDEX active_player_reserves ON player_records (player_id) WHERE kind = 'reserve' AND state = 'active';
CREATE INDEX unfinished_games ON player_history (player_id, occurred_at, sequence_no)
    WHERE kind = 'game' AND event_type = 'started';
CREATE INDEX pending_transfers ON player_records
    ((greatest((document::json->>'due_at')::bigint, (document::json->>'lease_until')::bigint)), id COLLATE "C")
    WHERE kind = 'outbox' AND (document::json->>'complete')::boolean = false;

CREATE TABLE game_tables (
    id text PRIMARY KEY,
    revision bigint NOT NULL CHECK (revision >= 0),
    status text NOT NULL,
    match_id text,
    session_id text,
    listing jsonb NOT NULL,
    document text NOT NULL
);
CREATE TABLE game_sessions (
    id text PRIMARY KEY,
    table_id text NOT NULL REFERENCES game_tables(id),
    match_id text NOT NULL UNIQUE,
    revision bigint NOT NULL CHECK (revision >= 0),
    checkpoint text NOT NULL
);
CREATE TABLE table_seats (
    table_id text NOT NULL REFERENCES game_tables(id),
    seat_number integer NOT NULL CHECK (seat_number > 0),
    player_id text NOT NULL,
    participation_id text NOT NULL UNIQUE,
    reservation_id text UNIQUE,
    PRIMARY KEY (table_id, seat_number),
    UNIQUE (table_id, player_id)
);
CREATE TABLE command_receipts (
    actor_id text NOT NULL,
    target_id text NOT NULL,
    command_id text NOT NULL,
    fingerprint text NOT NULL,
    response text NOT NULL,
    controller_id text NOT NULL,
    PRIMARY KEY (actor_id, target_id, command_id)
);
CREATE TABLE settlement_jobs (
    match_id text PRIMARY KEY,
    table_id text NOT NULL REFERENCES game_tables(id),
    room_id text NOT NULL,
    item_id text NOT NULL,
    fingerprint text NOT NULL,
    plan text NOT NULL,
    complete boolean NOT NULL DEFAULT false
);
CREATE INDEX pending_settlements ON settlement_jobs (match_id) WHERE NOT complete;
CREATE TABLE demo_engines (
    id text PRIMARY KEY,
    engine_id text NOT NULL,
    active_player text,
    revision bigint NOT NULL CHECK (revision >= 0),
    document text NOT NULL
);
CREATE INDEX active_demo_rounds ON demo_engines (active_player) WHERE active_player IS NOT NULL;
CREATE TABLE provider_remote (
    operation_id text PRIMARY KEY,
    request text NOT NULL,
    result text NOT NULL
);
CREATE TABLE host_claims (player_id text PRIMARY KEY, claims text NOT NULL);
CREATE TABLE controller_grants (
    target_id text NOT NULL,
    player_id text NOT NULL,
    controller_id text NOT NULL,
    PRIMARY KEY (target_id, player_id)
);
