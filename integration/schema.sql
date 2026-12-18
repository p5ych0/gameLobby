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
    PRIMARY KEY (kind, id)
);
CREATE UNIQUE INDEX one_engine_placement ON catalog_records (engine_id, instance_id) WHERE kind = 'item';
CREATE INDEX room_items ON catalog_records (room_id) WHERE kind = 'item';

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

CREATE TABLE game_tables (
    id text PRIMARY KEY,
    revision bigint NOT NULL CHECK (revision >= 0),
    status text NOT NULL,
    match_id text,
    session_id text,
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
CREATE TABLE demo_engines (
    id text PRIMARY KEY,
    engine_id text NOT NULL,
    revision bigint NOT NULL CHECK (revision >= 0),
    document text NOT NULL
);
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
