# Card table reads and funding

## Catalogue contract

Use `CatalogViews::search` for discovery. For the eight card profiles, a list
entry exposes the current public specification, availability, revision, entry
range, free seats, status and occupied count. Fetch a single item through
`CatalogViews::item` for an authorized game view. A list never contains the
table checkpoint, controller, roster, session ID, actions, history or private
hand. The compact projection is updated in the same SQL statement as the table
revision. A failed session, seat or balance write rolls both back.

`PgCatalogStore` filters by room, engine, profile and the exclusive public ID
cursor before applying the limit. For card tables it also filters by room and
item availability, free seats, entry unit and the inclusive buy-in range. A
scalar subquery probes the unique table key as the ordered scan advances.
The public listing and generated room invitation array use JSONB. Private
table state and checkpoints keep their original codecs. The baseline schema
derives visibility, ownership and invitations from each room document, so
updates and rollbacks cannot leave stale access rows. Separate partial indexes
support public and owned rooms. A GIN index narrows invitations by recipient.
An exact check requires the same invitation to be unrevoked and to expire
strictly after the supplied clock time. Management claims use exact string IDs.
These conditions apply before the room or item limit, including cursor pages.

The core still checks visibility and the final typed filter. It fetches rooms
and public card listings in batches. Room lists use one grouped count per page.
Providers with different entry domains retain their own filter semantics.
Concurrent access changes and third-party filters can require further batches.
Catalogue discovery can span multiple statements and pages. A result is an
observation at read time, with no guarantee a seat remains open. Commands
recheck authority and compare revisions under locks before moving any funds.

## Sparse private catalogue on 19 December 2026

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
