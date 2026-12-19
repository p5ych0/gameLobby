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
timestamp/sequence cursor. The first extra row signals that another page exists.
The primary key supports ordered owner reads. `history_match` additionally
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
