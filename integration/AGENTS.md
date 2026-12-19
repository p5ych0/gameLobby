# GameLobby PostgreSQL integration

Follow [the GameLobby rules](../AGENTS.md) for code quality, transactions,
review and publication. This directory owns cross-package adapters. Keep those
dependencies out of the core. Run the commands below from this directory.

## Consistency and access

- Use one application, PDO connection, transaction owner and authenticated
  context per request or job. Isolate live coroutines. Nested units use
  savepoints. Roll back projections, receipts, claims, reservations, table
  state and outbox writes together on failure.
- Use host identity. Recheck profile, room or active session rights and
  controller authority before exposing a receipt. Keep checkpoints, private
  cards, random streams and provider secrets private.
- Route hosted closure through guarded removal. Settle on locked terms exactly
  once, even with pending configuration. Enforce `uniform` for competitive and
  balance-reserving tables. Check the separate server-derived Blackjack house
  account and its owner across locking, reservation, restoration and payout.
- Distinguish whole chips from integer accounting units. Check disconnect and
  reservation deadlines separately under lock, including reconnect and repeated
  maintenance at each boundary. Never truncate participants for settlement.

## Queries and verification

- Push filtering, ordering and page limits into SQL before hydration. Preserve
  the core visibility and policy checks. Use exclusive ID or time and sequence
  cursors. Bound pages, batch related reads and group counts. Update public
  summaries and history projections atomically with their source records.
  Listings must not decode private checkpoints.
- Match indexes in the baseline schema to filters and ordering. Compare query
  plans with `EXPLAIN (ANALYZE, BUFFERS)` on representative disposable data.
  Run `bash scripts/check.sh benchmark` for history changes. Compare equivalent
  rows, cursors, query counts, latency and memory before and after changes.
  See [history](docs/PLAYER-READS.md) and [tables](docs/TABLE-READS.md).
- Use only the guarded disposable Compose PostgreSQL instance. Preserve run
  identity and empty-schema checks. Never accept an external database DSN.
  Record all source revisions. Run `bash scripts/check.sh` for normal checks,
  `bash scripts/coverage.sh` for full verification and `bash scripts/demo.sh`
  for the end-to-end scenario. Verify real process races, coroutine ownership,
  rollback faults, duplicate or late commands, exact balances and recovery.
- For host-facing changes also run the sibling GameOctane HTTP and restart
  checks. Process or Fiber tests alone cannot establish Octane behavior.
