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
CREATE STATISTICS room_visibility (mcv, dependencies) ON kind, room_public, status FROM catalog_records;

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
-- Closure and dispatch must agree even when restored metadata is stale.
CREATE INDEX owner_accounts ON player_records ((document::json->>'player_id')) WHERE kind = 'account';
CREATE INDEX pending_player_transfers ON player_records ((document::json #>> '{request,player_id}'))
    WHERE kind = 'transfer' AND (CASE WHEN document IS JSON OBJECT THEN document::json->>'status' END) = 'pending';
CREATE INDEX pending_transfers ON player_records
    ((greatest((document::json->>'due_at')::bigint, (document::json->>'lease_until')::bigint)), id COLLATE "C")
    WHERE kind = 'outbox' AND (document::json->>'complete')::boolean = false;

CREATE TABLE game_tables (
    id text PRIMARY KEY,
    owner_id text NOT NULL,
    bank_id text,
    revision bigint NOT NULL CHECK (revision >= 0),
    status text NOT NULL,
    match_id text,
    session_id text,
    listing jsonb NOT NULL,
    document text NOT NULL
);
CREATE INDEX live_tables_by_owner ON game_tables (owner_id) WHERE status <> 'closed';
CREATE INDEX live_tables_by_bank ON game_tables (bank_id) WHERE bank_id IS NOT NULL AND status <> 'closed';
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
CREATE INDEX occupied_seats_by_player ON table_seats (player_id);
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
-- Compute spectator fields on writes so listings never have to read a private document.
CREATE FUNCTION participant_count(members jsonb) RETURNS bigint LANGUAGE sql IMMUTABLE STRICT AS $$
    SELECT CASE WHEN jsonb_typeof(members) = 'array' THEN jsonb_array_length(members)
        ELSE (SELECT count(*) FROM jsonb_object_keys(members)) END
$$;

CREATE TABLE demo_engines (
    id text NOT NULL,
    engine_id text NOT NULL,
    active_player text,
    revision bigint NOT NULL CHECK (revision >= 0),
    document text NOT NULL,
    source_engine text GENERATED ALWAYS AS (document::jsonb #>> '{spec,spec,engine}') STORED,
    source_revision bigint GENERATED ALWAYS AS ((document::jsonb->>'revision')::bigint) STORED,
    busy boolean GENERATED ALWAYS AS ((document::jsonb->>'busy')::boolean) STORED,
    closed boolean GENERATED ALWAYS AS ((document::jsonb->>'closed')::boolean) STORED,
    rounds bigint GENERATED ALWAYS AS ((document::jsonb->>'rounds')::bigint) STORED,
    invalidations bigint GENERATED ALWAYS AS ((document::jsonb->>'consentInvalidations')::bigint) STORED,
    pockets integer GENERATED ALWAYS AS ((document::jsonb #>> '{spec,spec,fields,pockets}')::integer) STORED,
    participants bigint GENERATED ALWAYS AS (participant_count(document::jsonb->'members')) STORED,
    PRIMARY KEY (engine_id, id)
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

-- A disposable host projection. Business records remain authoritative.
CREATE TABLE work_schedule (
    kind text NOT NULL CHECK (kind IN ('maintenance', 'settlement', 'transfer')),
    subject text NOT NULL,
    ready_at bigint NOT NULL,
    deadline bigint,
    lease text,
    failures integer NOT NULL DEFAULT 0,
    PRIMARY KEY (kind, subject)
);
CREATE INDEX ready_work ON work_schedule (kind, ready_at, subject);

CREATE FUNCTION work_time() RETURNS bigint LANGUAGE sql STABLE AS $$
    SELECT floor(extract(epoch FROM statement_timestamp()))::bigint
$$;

-- Spread periodic safety checks across the hour. Do not postpone an earlier event.
CREATE FUNCTION maintenance_time(target text, deadline bigint, checked_at bigint) RETURNS bigint LANGUAGE sql STABLE AS $$
    SELECT least(deadline, work_time() + 1800 + abs(hashtext(target)::bigint) % 1800,
        (SELECT min(g.expires_at) FROM table_seats s
         JOIN game_tables t ON t.id = s.table_id AND t.status = 'waiting'
         JOIN catalog_records i ON i.kind = 'item' AND i.engine_id = 'cards' AND i.instance_id = s.table_id
         JOIN room_grants g ON g.room_id = i.room_id AND g.recipient = s.player_id
         WHERE s.table_id = target AND (checked_at IS NULL OR g.expires_at > checked_at)))
$$;

CREATE FUNCTION wake_actor() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    actor text;
BEGIN
    IF TG_TABLE_NAME = 'host_claims' THEN
        actor := COALESCE(NEW.player_id, OLD.player_id);
    ELSE
        actor := NEW.id;
    END IF;
    UPDATE work_schedule SET ready_at = least(ready_at, work_time()), lease = NULL
    WHERE kind = 'maintenance' AND subject IN (SELECT table_id FROM table_seats WHERE player_id = actor);
    RETURN NULL;
END;
$$;
CREATE TRIGGER wake_profile AFTER UPDATE OF document ON player_records
    FOR EACH ROW WHEN (NEW.kind = 'profile' AND OLD.document::json->>'status' IS DISTINCT FROM NEW.document::json->>'status')
    EXECUTE FUNCTION wake_actor();
CREATE TRIGGER wake_claims AFTER INSERT OR UPDATE OR DELETE ON host_claims
    FOR EACH ROW EXECUTE FUNCTION wake_actor();

CREATE FUNCTION wake_room() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE work_schedule SET ready_at = least(ready_at, work_time()), lease = NULL
    WHERE kind = 'maintenance' AND subject IN (
        SELECT instance_id FROM catalog_records WHERE kind = 'item' AND room_id = NEW.id AND engine_id = 'cards'
    );
    RETURN NULL;
END;
$$;
CREATE TRIGGER wake_admission AFTER UPDATE OF document ON catalog_records
    FOR EACH ROW WHEN (NEW.kind = 'room' AND (NEW.room_public IS DISTINCT FROM OLD.room_public OR
        NEW.document::json->>'invitations' IS DISTINCT FROM OLD.document::json->>'invitations'))
    EXECUTE FUNCTION wake_room();

CREATE FUNCTION schedule_finance() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    target text;
    done boolean;
    due bigint;
BEGIN
    IF TG_ARGV[0] = 'transfer' THEN
        target := NEW.id;
        done := (NEW.document::json->>'complete')::boolean;
        due := greatest((NEW.document::json->>'due_at')::bigint, (NEW.document::json->>'lease_until')::bigint);
    ELSE
        target := NEW.match_id;
        done := NEW.complete;
        due := work_time();
    END IF;
    IF done THEN
        DELETE FROM work_schedule WHERE kind = TG_ARGV[0] AND subject = target;
    ELSE
        INSERT INTO work_schedule(kind, subject, ready_at) VALUES (TG_ARGV[0], target, due)
        ON CONFLICT (kind, subject) DO UPDATE SET ready_at = EXCLUDED.ready_at, lease = NULL, failures = 0;
    END IF;
    RETURN NULL;
END;
$$;
CREATE TRIGGER schedule_outbox AFTER INSERT OR UPDATE OF document ON player_records
    FOR EACH ROW WHEN (NEW.kind = 'outbox') EXECUTE FUNCTION schedule_finance('transfer');
CREATE TRIGGER schedule_payout AFTER INSERT OR UPDATE OF complete ON settlement_jobs
    FOR EACH ROW EXECUTE FUNCTION schedule_finance('settlement');
