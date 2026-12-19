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
Generated catalogue fields come from the current document. Only the public
listing uses JSONB. Full table state and checkpoints keep their original codecs.

The core still checks visibility and the final typed filter. It fetches rooms
and public card listings in batches. Room lists use one grouped count per page.
Providers with different entry domains retain their own filter semantics.
Post-filtering can require more batches for private rooms or third-party engines.
Catalogue discovery can span multiple statements and pages. A result is an
observation at read time, with no guarantee a seat remains open. Commands
recheck authority and compare revisions under locks before moving any funds.

## Measurements on 19 December 2026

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
