# Player reads and financial integrity

## Transaction boundaries

The same PostgreSQL transaction owns the source record and each owner-specific
projection in `player_history`. A multi-party settlement adds a row per player
containing only that player's movement. A game completion updates its original
row and preserves the cursor key. Rollback discards all related writes.
The source journal stays append-only. The extra table and indexes trade space
and write work for bounded reads. Only the empty test database uses this schema.

`BalanceHistory` and `GameHistory` verify ownership before querying. PostgreSQL
filters kind, owner, inclusive time bounds, requested metadata and the exclusive
cursor. Game pages compare (start time, sequence). Balance pages compare
(sequence, posting time). Always pass back both cursor fields unchanged.
The first extra row signals that another page exists. The primary key supports
game reads, `history_postings` supports the journal order and `history_match`
supports engine/match filters. Selective combinations without a matching index
can require examining more candidate rows than the returned page.

The returned document preserves the original values. Metadata columns are
lookup keys only. String filters exclude non-string journal correlations,
including numbers that would otherwise be coerced by PDO. Percent encoding
preserves embedded zero bytes. Strings longer than the 128-byte identifier
limit use a separate `#`-prefixed SHA-256 key to bound the index entry size.

`active_reserves` narrows active rows by engine and match, with participation
available for a single game-history start. Settlement reads the entire active
set for that engine and match to detect omitted payouts. `pending_transfers`
indexes incomplete work by the later of due time and lease expiry, with
bytewise operation ID as a tiebreaker. A poll fetches only IDs. The worker
still checks eligibility under lock before making an external request.

`CorrectionRaceTest` uses independent PHP processes and database backends.
The original posting can have one full reversal. A failed outer transaction
releases the unique claim and reverts the owner's projection. A contradictory
event for a completed transfer can reach reconciliation even while the rightful
owner of its provider reference is being confirmed.

## Reproducing the balance history benchmark

Run `bash scripts/check.sh benchmark` in `gameLobby/integration`. The normal
Compose guard creates a disposable PostgreSQL service. The benchmark compares
the former full journal scan, PHP projection, filter and sort against the
indexed page on identical synthetic records. Each tenth entry belongs to the
target player. Timestamps repeat across 500 entries to exercise sequence ties.
The benchmark checks that all 20 items and the next cursor match. It prints
the median PHP wall time of three pairs after a warm-up and a separate
`EXPLAIN (ANALYZE, BUFFERS)` plan. The increased PHP memory allowance applies
only to this benchmark because the scan retains all decoded documents.

Local Compose run on 2026-12-19 with PostgreSQL 17 and PHP 8.5.11

| Journal rows | Scan documents | SQL documents incl. lookahead | Scan median, ms | Indexed median, ms | SQL shared buffer hits |
| ---: | ---: | ---: | ---: | ---: | ---: |
| 1,000 | 1,000 | 21 | 16.415 | 0.898 | 16 |
| 100,000 | 100,000 | 21 | 2,183.250 | 1.363 | 17 |

Both plans used a forward index scan on `player_history_pkey` with 21 actual
rows below `Limit`. These measurements cover a single owner page with warm
buffers. They exclude seeding, write amplification, HTTP, concurrency and
production storage latency.

A second clean run after the final metadata and catalogue changes returned
the same pages, cursors and buffer counts. The warm medians were 9.495 ms
and 0.669 ms for 1,000 entries, then 1,385.638 ms and 1.233 ms for 100,000.
The shared host varied in load between runs. Both runs returned exactly
21 documents for each indexed request.

## Deferred settlement and owner publication order

`CardFunding` passes the worker clock to GamePlayer. An immutable result
completed at time T can post at T+3 after a withdrawal at T+1 and its
confirmation at T+2. The statement follows journal sequence even if a worker's
clock trails another worker. The game record keeps T. Savepoints roll back
the accounting projection, game completion, postings and job completion
together. Retrying a committed payout preserves its original posting time.

`DeferredPostingHistoryTest` compares the last statement balance to the
account after rollback, delayed payment and replay. `BalanceRaceTest` races
a deposit against a settlement at the same timestamp. `OwnerPostingOrderTest`
uses a second PostgreSQL backend to verify that a withdrawal waits for an
earlier posting to the same owner in a different asset. PostgreSQL sequences
alone can allocate values before another backend commits. Holding the owner's
profile lock through commit keeps a later sequence from becoming visible first.

### Indexed page comparison on 19 December 2026

The baseline used GameLobby `fb728c3`, GamePlayer `3e98a7d`, CardGames
`27a77c8` and CardDeck `81a9298`, with the same peak-memory and page-hash
instrumentation as the updated benchmark. Both indexed reads used one SELECT,
returned 21 documents including lookahead, and allocated 118,184 additional
peak PHP bytes in the last pair. The full page and cursor hashes matched for
both sizes. The fixtures have monotonically increasing times with ties.
Separate tests exercise reversals of clock order.

| Rows | Old time-first index, ms | New sequence-first index, ms | Shared buffer hits before / after |
| ---: | ---: | ---: | ---: |
| 1,000 | 0.582 | 0.529 | 16 / 16 |
| 100,000 | 1.083 | 0.864 | 17 / 17 |

PostgreSQL used `player_history_pkey` before and the partial
`history_postings` index afterwards. These are three-pair warm medians under
shared host load. They verify bounded reads on this dataset. Small changes
in wall time may reflect load. The benchmark's `before_median_ms` and
`after_median_ms` fields compare full scan and indexed page in a single run.
The table above compares the indexed field across the two runs.

## Verifying a restored database before opening the service

Keep requests, workers and other writers stopped throughout verification.
In a prepared integration PHP container with the restored, guarded Compose
database for the same run and Composer dependencies installed, run
`php scripts/verify-restored.php` from the integration directory. The command
requires the existing run identity and accepts only the isolated Compose DSN.
Do not run initialization or the test harness against the restored database.
The harness creates a fresh test setup and resets fixtures.

1. `RestoredTransferAudit` checks account owner projections and reads transfer,
   profile, outbox, schedule and journal records in batches of 256. It checks
   operation keys, owners, directions, statuses and leases. Each pending
   operation must have scheduled work due at the later of the outbox deadline
   and lease expiry, subject to temporary host claims and retry backoff.
   A blocked owner may have pending work. A closed owner may not.
   The audit joins receipt entries to transfer postings in both directions.
   It uses the same `TransferPosting` constructors as live writes to verify
   ordered IDs, owner, provider, operation, asset, amounts, buckets and
   fingerprints. This detects missing holds and orphan terminal postings.
2. `LedgerAudit` independently reconstructs balances and checks promised
   credit. The two audits use separate read-only repeatable-read snapshots.
   Neither audit contacts providers or repairs financial data.

Require exit code zero before resuming service. On failure keep the service
offline, investigate the reported phase against trusted records and repeat
both checks after recovery. These checks establish internal consistency.
Provider reconciliation still uses the original operation ID and status lookup.

Profile closure holds the owner's profile lock and checks pending operations
and account balances by document owner. The baseline partial expression
indexes `pending_player_transfers` and `owner_accounts` match these predicates.
Older databases with only the metadata indexes remain readable, but an
absence check may scan history. Check index **definitions** and query plans
before serving large restored datasets. The verifier never installs indexes.

In local PostgreSQL 17 Compose tests with 100,000 transfers, 1% pending,
the document lookup used an index scan with two shared buffer hits for a
match and one for absence. Warm medians over 51 lookups were 0.243 and
0.244 ms respectively. On the older indexes the absence check took 86.334 ms
over three runs. The separate transfer audit took 2.086 s for this dataset
of pending and failed top-ups, which have no journal entries. A second dataset
with 10,000 successful top-ups and their 10,000 postings took 1.124 s.
Both audit times are medians of three runs and exclude seeding, the separate
ledger rebuild and external provider calls.

## Consistent ledger reconciliation

`LedgerAudit::verify` uses `PlayerStore::readSnapshot`. PostgreSQL starts an
independent REPEATABLE READ READ ONLY transaction; invoking it from an existing
transaction fails without committing, rolling back, or changing that transaction.
Concurrent writers remain unblocked by the audit reads. Owner movement documents
include `correction_of` (original journal ID for corrections; null otherwise).

Reconciliation classifies the transfer document even when the derived status
is stale. Only known withdrawals and terminal top-ups can be excluded.
Missing classifications, invalid JSON and non-object documents produce an
audit discrepancy. The projection sends only pending amounts or an invalid
record marker to PHP. The database still scans transfer history.

Run `bash scripts/check.sh audit` for a guarded disposable PostgreSQL benchmark of
full ledger reconstruction at 1,000, 10,000 and 100,000 journal entries. Fixture
insertion is excluded from elapsed reconstruction time. Output includes peak PHP
memory and a deterministic result hash for comparison with the independent
GamePlayer MemoryStore benchmark. Older source without `applyInPlace` is limited
to 1,000 entries in this full-rebuild mode; larger old projection-loop measurements
have their own explicit time budget and report incomplete runs.
