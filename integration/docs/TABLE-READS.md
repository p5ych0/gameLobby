# Public listings and card table funding

## Catalogue contract

Use `CatalogViews::search` for discovery. For the eight card profiles, a list
entry exposes the current public specification, availability, revision, entry
range, free seats, status and occupied count. Fetch a single item through
`CatalogViews::item` for an authorized game view. A list never contains the
table checkpoint, controller, roster, session ID value, actions, history or
private hand. The compact projection is updated in the same SQL statement as
the table revision. A failed session, seat or balance write rolls both back.

Slot and roulette providers implement `PublicListings`. Each provider fetches
its page in one query using stored public columns computed on write. Public
queries avoid fetching or decoding the private engine document. The key for
reads, writes, locks and removal is the pair of engine and instance IDs. A missing ID, foreign engine or inconsistent
revision fails the read. A live round exposes participant counts. The viewer's
own participation and session ID are always null on a list.
Individual demo instances, like card instances, restore as handles. The
first operation reads the instance and validates its provider and revision
in one query. Later operations read fresh state. A normal public detail read
needs one placement, one room and one validated engine instance.

The catalogue consults engine descriptors for seat and entry filters. When
only one engine qualifies, the query can use its ordered index even without
an explicit engine parameter. A zero seat minimum still requires seat support.
`PgCatalogStore` applies the engine, room, profile and exclusive ID cursor
before the limit. For both availability values the query considers room status,
item admission and public engine state for cards, slots and roulette. It can
also check free seats and inclusive entry terms on the unique card table key.
Column statistics capture the dependence between kind, status, engine
and profile. This helps PostgreSQL estimate the number of matching items.

Partial indexes support public rooms and owners. For private room grants
a trigger maintains the maximum unrevoked expiration per room and recipient
in `room_grants` in the room write transaction. A later revoked invitation
cannot extend an earlier valid one. The `current_grants` index selects the
recipient and deadlines strictly beyond the supplied clock time. This excludes
expired invitations without a background sweep or a timestamp-dependent
partial index. Managed room claims must be exact string IDs.

Authenticated searches probe for a 257th current grant before choosing a
plan. For sparse grants the query can start with a small array of eligible
room IDs. For many grants it can scan ordered items and probe individual
room grants until the page fills. Both paths recheck all applicable grants.
The threshold only selects a plan. A change between the probe and candidate
query cannot truncate the visible set. A large set of valid grants concentrated
late in the requested order can still mean many index probes.

The core rechecks current visibility and applies the original typed filter.
Concurrent changes and additional provider constraints can require further
batches. Discovery spans multiple statements. Commands recheck authority
and revisions under locks before moving funds.

## Current measurements

See [catalogue measurements](CATALOG-BENCHMARK.md) for the current script,
raw output format, concurrent client and reproduction instructions.

## Earlier mixed and private catalogue measurements on 19 December 2026

Run `bash scripts/check.sh catalog` from `gameLobby/integration` in the suite
workspace. For the baseline use GameLobby `fb728c3`, CardGames `27a77c8`,
GamePlayer `3e98a7d`, CardDeck `81a9298` and copy only GameLobby `dedd9b9`'s
`integration/scripts/catalog.php` into that separate workspace. Both
executions use the checkout's own schema, default PHP 8.5.11 image without
PCOV and isolated PostgreSQL 17. Parse the two JSON lines starting with
`{"size":` for individual samples, ordered IDs, page hashes and query plans.

- Public data repeats one Holdem table, one slot and one European roulette
  placement per room, ending with one table. A spectator reads the first 20
  matching placements. `mixed` selects every engine, `seats` requests at
  least one free seat with no engine ID, and each named engine has its own run.
- Private data uses one Holdem table per room. `guest_1` and `guest_20`
  have access to every thousandth room and request one or twenty items.
  `stale_20` has the same access plus an invitation in each remaining room
  that has expired at the test clock or has been revoked. Other recipients
  can have current grants in the same rooms. The owner sees all rooms.
  At 1,000 rooms each guest receives one item, even with a limit of 20.
- After ANALYZE, each case uses one warm-up and 101 measured calls, checking
  expected IDs and stable serialized output each time. All 18 before and after
  page hashes matched. The median uses ordered sample 51 and nearest-rank
  p95 uses sample 96. Query count, rows delivered by PDO and additional peak PHP
  heap above the pre-call level are medians. Times include PHP and SQL through
  `CatalogViews::search`. Setup, HTTP, authentication, serialization for
  verification and query plans are outside the timer.

| Items | Case | Queries before → after | Rows to PHP | Peak bytes | Median ms | p95 ms |
| ---: | --- | ---: | ---: | ---: | ---: | ---: |
| 1000 | mixed | 42 → 5 | 73 → 47 | 221848 → 221848 | 7.381 → 3.556 | 9.459 → 4.450 |
| 1000 | seats | 129 → 3 | 222 → 60 | 370784 → 547424 | 26.701 → 4.857 | 30.560 → 7.191 |
| 1000 | cards | 3 → 3 | 60 → 60 | 547136 → 547136 | 2.263 → 3.199 | 2.941 → 4.983 |
| 1000 | slot | 62 → 3 | 100 → 60 | 532096 → 532096 | 10.070 → 2.517 | 12.029 → 3.760 |
| 1000 | roulette | 62 → 3 | 100 → 60 | 533056 → 533056 | 9.835 → 2.800 | 12.625 → 4.260 |
| 1000 | guest_1 | 3 → 3 | 3 → 3 | 32192 → 31888 | 1.340 → 1.221 | 1.599 → 2.028 |
| 1000 | guest_20 | 3 → 3 | 3 → 3 | 32192 → 31888 | 1.288 → 1.024 | 1.552 → 1.538 |
| 1000 | stale_20 | 3 → 3 | 3 → 3 | 32192 → 31888 | 5.988 → 0.972 | 7.732 → 1.294 |
| 1000 | owner_20 | 3 → 3 | 60 → 60 | 586664 → 586360 | 2.268 → 1.814 | 2.815 → 2.586 |
| 100000 | mixed | 42 → 5 | 73 → 47 | 221848 → 221848 | 6.087 → 2.632 | 7.847 → 3.625 |
| 100000 | seats | 129 → 3 | 222 → 60 | 370784 → 547424 | 18.895 → 2.787 | 24.517 → 3.742 |
| 100000 | cards | 3 → 3 | 60 → 60 | 547136 → 547136 | 1.985 → 2.161 | 2.795 → 2.714 |
| 100000 | slot | 62 → 3 | 100 → 60 | 532096 → 532096 | 8.203 → 2.367 | 10.442 → 3.078 |
| 100000 | roulette | 62 → 3 | 100 → 60 | 533056 → 533056 | 8.537 → 2.307 | 10.224 → 3.232 |
| 100000 | guest_1 | 3 → 3 | 3 → 3 | 32192 → 31888 | 2.503 → 1.755 | 3.526 → 2.691 |
| 100000 | guest_20 | 3 → 3 | 60 → 60 | 586664 → 586360 | 4.250 → 3.545 | 5.869 → 5.480 |
| 100000 | stale_20 | 3 → 3 | 60 → 60 | 586664 → 586360 | 105.114 → 2.994 | 121.987 → 7.515 |
| 100000 | owner_20 | 3 → 3 | 60 → 60 | 586664 → 586360 | 2.269 → 2.881 | 2.974 → 3.925 |

For every distinct SQL text in the final call, the script repeats its first
parameter set under `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)`. At 100,000
items the stale-invitation candidate plan originally visited 20,000 items
and checked the corresponding invitation arrays before finding 20 results.
The new plan found 100 eligible room grants with `current_grants`, probed
`room_items` 100 times and selected the first 20. Shared buffer hits for this
query fell from 81,898 to 809. The seat search used `engine_items` and
20 table probes. The owner plan stopped after 20 profile index entries
without executing the grant subplan at either size.

The seat search uses 176,640 more peak PHP bytes because one full page
now hydrates 20 distinct rooms together. Previously each partial batch
held only seven or eight rooms. Card-only medians increased at both sizes
and the owner's large-page median rose by 0.612 ms with unchanged row and
query counts. These local serial samples include host contention. They
do not measure write cost, sustained concurrency or production latency.
Updating a room refreshes its grants. The grant subquery may materialize
many IDs for users with very many simultaneous valid invitations.
That distribution deserves its own workload before a broad deployment.

## Earlier sparse private catalogue on 19 December 2026

To reproduce the earlier three-sample workload below use the script
from GameLobby `fb728c3`, before the mixed catalogue changes.

From the integration root run `bash scripts/check.sh catalog`. Each size
uses one private room and one waiting Holdem placement per record. Each
room has one invitation. Player 1002 has a valid invitation to every
thousandth room. Player 1001 owns them all. The first guest result is
`i001000`. At 1,000 rooms a request for 20 entries returns only one.
The benchmark calls `CatalogViews::search` with engine `cards` and profile
`holdem`. It checks the expected IDs in order on every call. All six
serialized page hashes matched the baseline.

To reproduce the baseline, use a separate checkout of GameLobby at
`330642f` with CardGames `eb248b8`, GamePlayer `8b78bfb` and CardDeck
`81a9298`. Copy only `integration/scripts/catalog.php` and the updated
`integration/scripts/check.sh` into that checkout and run the same command.
Keep each checkout's own schema. Both runs used the configured PHP 8.5.11
image without PCOV, disposable PostgreSQL 17, ANALYZE, a warm-up and three
timed requests per case. Compare before → after.

| Rooms | Viewer | Limit | Items | Queries | Rows to PHP | Peak bytes | Median ms |
| ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| 1,000 | guest | 1 | 1 | 2001 → 3 | 2001 → 3 | 42368 → 31320 | 416.849 → 1.199 |
| 1,000 | guest | 20 | 1 | 102 → 3 | 2001 → 3 | 740848 → 31320 | 53.486 → 0.901 |
| 1,000 | owner | 20 | 20 | 3 → 3 | 60 → 60 | 571328 → 571824 | 1.236 → 1.462 |
| 100,000 | guest | 1 | 1 | 2001 → 3 | 2001 → 3 | 42368 → 31320 | 381.070 → 3.696 |
| 100,000 | guest | 20 | 20 | 2020 → 3 | 40020 → 60 | 795352 → 571824 | 1118.853 → 4.815 |
| 100,000 | owner | 20 | 20 | 3 → 3 | 60 → 60 | 571328 → 571824 | 1.349 → 2.088 |

Queries and rows count prepared SELECT executions and rows delivered by
PDO, including room and public listing batches. Peak bytes measure the
additional PHP heap at peak above the pre-call level. The timer excludes
seeding, authentication, connection setup, EXPLAIN and HTTP. Each JSON
result includes all samples and the first candidate query's separate
`EXPLAIN (ANALYZE, BUFFERS)` plan.

The larger guest page fetched 20 placements, 20 rooms and 20 public
summaries. Internally, the candidate plan found 100 invitation matches
through `invited_rooms`, checked those grants and probed `room_items`
100 times before ordering the visible items. The owner still needed three
queries and paid about 0.74 ms extra at 100,000 rooms. This trade-off and
index maintenance costs matter for workloads dominated by broad access.
The measurements are local observations on a shared machine. They do
not estimate write cost or production throughput.

## Earlier public catalogue measurements on 19 December 2026

These PHP 8.5.11 calls used isolated Compose PostgreSQL 17 services. Each call
returned one matching placement in a mixed public room with one running
two-player Holdem table and one slot. The baseline used gameLobby `b1ae916`
and CardGames `6cdd579`. Each series had 31 calls. Timings include PHP and
database access. Payload size is the serialized placement in bytes.

| Requested engine | Median before / after, ms | p95 before / after, ms | Bytes before / after |
| --- | ---: | ---: | ---: |
| cards | 50.645 / 0.822 | 89.964 / 1.273 | 2780 / 569 |
| slot | 49.431 / 1.080 | 59.950 / 1.618 | 368 / 386 |

A separate synthetic first-page check isolated SQL filtering. Every tenth
Holdem listing accepted players. The request selected 20 available tables with
six free seats and a 600 whole-chip entry. Each sample checked the ordered IDs
000010 through 000200 in steps of ten. The baseline for this comparison already
used compact public listings and applied the dynamic filters in PHP. Both
versions used one warm-up and 11 timed calls.

| Placements | Median before SQL availability filtering, ms | Final median, ms |
| ---: | ---: | ---: |
| 1,000 | 15.983 | 2.754 |
| 100,000 | 15.339 | 2.810 |

In both final plans `visible_items` visited 200 candidates and discarded 180.
The query returned 20 placements, with one batch of 20 public table summaries.
An intermediate EXISTS join scanned all 100,000 table rows. Its plan took
90.530 ms compared with 1.054 ms for the final candidate query on that same
dataset. Those plan times exclude PHP and the other page queries. The figures
depend on data distribution and concurrent machine load. They exclude HTTP,
write overhead, general throughput and production latency.

## Dedicated Blackjack bank

The trusted host must provision a separate profile for
`HouseAccount::forOwner($ownerId)` and fund its CHIP balance before starting
a reserved Blackjack match. The reserved namespace consists of `house:`
followed by the lowercase SHA-256 digest of the owner ID. Treat this value as
an accounting identity and keep it out of personal authentication. Only the
server chooses it. A missing or underfunded bank prevents start atomically.

The same owner can play using their personal account. All their Blackjack
tables share the bank, with a separate reservation per match. Profile and
account locks include that identity in the ordinary deterministic lock order.
`HouseBankRaceTest` races two tables for the last 500 bank chips. Only one can
start until the winning table settles. `HouseBankTest` fixes the shoe only in
the test and checks an eleven-chip natural. The 3:2 net gain is 33 half-chip
units, leaving personal and house balances of 3033 and 1967 after replay.

### Personal admission and confirmation deadlines

Each standalone `views->item` or `commands->actions` call uses a PostgreSQL
`REPEATABLE READ READ ONLY` transaction. The placement, room, table, session,
profiles and funds read inside the call share one snapshot. A change committed
during that read becomes visible on the next standalone call. Neither call
acquires advisory locks for an engine, table or session.

Inside a caller's transaction the read uses a savepoint and preserves the
caller's isolation level and uncommitted changes. At `READ COMMITTED`, successive
queries can see different commits. After the engine read, one query validates
the room and placement revisions together. The table and its private session
are read in one statement so that even a concurrent terminal action cannot
mix two checkpoints before validation. A mismatch retries the entire read,
including visibility and personal actions. After three failed attempts the read
raises a domain error. This check covers changes to the room and placement,
including terms and removal. It does not give the caller a new transaction-wide
snapshot of unrelated records. Commands still take their normal locks and
independently verify revisions, permissions and funds.

Waiting tables using owner-only start temporarily refuse new holds while their
owner profile is blocked, including owners who are not seated. Commands pin that
profile under the existing account-before-profile lock order and recheck admission.
Public catalogue availability applies the same predicate in SQL and batched listing
reads. Room suspension remains independent; reactivating an owner does not reopen
an administratively paused room. Active games retain their continuation rules.

Personal detail reads omit `join` or unfunded `ready` when the player's available
balance cannot cover the chosen contribution (the minimum for an unseated player).
`data.funding_requirement` explains `reason`, `action`, `asset`, `unit`,
`units_per_chip`, `required`, `available`, and `deficit`. Amounts are exact accounting
units: 200 units is 100 CHIP. Existing holds are not charged twice. This personal
projection does not change public availability and is not read for catalogue rows.
Command execution still performs authoritative reservation checks.

For an owner-start waiting table, a personal summary uses the same starter
decision for public acceptance and the preparation actions. When the owner
is the viewer, the roster check reuses that profile for the same controller.
A later read checks the owner again. Commands still check admission under
lock for join, ready, unready and start.
A funding hint is shown only if the corresponding join or ready action
survives all other action checks. A paused room, a blocked starter, a full
table for a guest or a disconnected seat cannot trigger a top-up hint.

Each personal summary computes the deficit once and uses that same wallet
observation for both action availability and the funding explanation. If new
individual contribution limits exclude a retained seat's old amount, no `ready`
funding hint is shown. Adding funds cannot make that amount valid, and the
existing leave/rejoin contract still applies.

Changing reserved-play terms releases the existing hold once and gives an unfunded
seat the configured reservation interval to confirm again. This deadline is saved
in the table checkpoint and scheduled for maintenance. Reads, reconnects and
repeated configuration cannot extend it; an earlier disconnect still expires first.

### Stale public projections and active invitation deadlines

Combined seat-count and entry filters apply their predicates only when the public
table ID, revision and status agree with the authoritative metadata. A missing or
stale summary remains a candidate for the normal batched consistency check; it must
not silently disappear because its obsolete seat count or entry interval fails a
filter. Valid nonmatching rows are still rejected in SQL before the page limit.
Room visibility, exclusive cursors and reads without private checkpoints remain
unchanged. `StaleCardCriteriaTest` covers explicit/mixed engines, combined criteria,
missing summaries and legitimate empty pages.

Invitation deadlines contribute to `maintenance_time` only for waiting tables.
Running and paused matches keep their continuation rights after ordinary expiry.
Profile changes and explicit access revocation still wake them through the existing
triggers; disconnect deadlines and periodic safety checks remain scheduled.
`ActiveGrantScheduleTest` covers multiple ordinary moves and a paused match;
`WorkScheduleTest` retains expiry-during-check coverage for waiting tables.
