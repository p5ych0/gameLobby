# Catalogue measurements on 19 December 2026

## Reproduce

Use the suite directory layout described in the integration README. From
`gameLobby/integration` run the following on a machine with Docker Compose.

```bash
set -o pipefail
bash scripts/check.sh catalog | tee /tmp/catalog-run.log
grep '^{"size":' /tmp/catalog-run.log > /tmp/catalog-run.jsonl
```

The script copies the packages into an isolated workspace. It uses the
configured PHP 8.5.11 CLI image without PCOV, a disposable PostgreSQL 17
database on tmpfs and a fresh schema. There is one JSON line per size.
Each case includes ordered IDs, a response hash for static pages, raw
samples and `EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON)` plans for each
distinct query text with its first parameter set from the last call.
The plans run outside the timer and illustrate one execution. Queries
inside a changing workload can take different paths.

For the baseline prepare a separate workspace using GameLobby `dedd9b9`,
CardGames `a0116ce`, GamePlayer `bc5b97a` and CardDeck `81a9298`.
Copy only `scripts/catalog.php` and `scripts/catalog-writer.php` from
this revision into that workspace's integration scripts. Run
`sed -i 's/, owner_id,/,/g' scripts/catalog.php` there to seed its original
table schema. Keep each workspace's own initialization SQL. The second
run uses the local stabilization changes on top of these revisions.

## Workloads

The public fixture alternates Holdem, slot and European roulette. Each
room has one of each, except the final partial room. Card tables have a
public listing and an intentionally unusable private checkpoint.
The first five cases request 20 placements. `seats` requires at least one
free seat without specifying an engine. The other four request either
all engines or a single engine.

The next phase sets every thousandth slot busy and leaves every
thousandth wheel free, starting at the 101st instance of each engine.
At 100,000 placements those rare states occur 34 times in about 33,333
instances of each type. `busy_slot` and `free_wheel` each ask for one
match after 100 opposite states. `mixed_busy` requests 20 unavailable
placements across all engines. `slot_100` asks for 100 available slots.

In `concurrent`, a separate PHP process sends alternating spin and collect
commands for the first slot, using fresh application contexts and
connections. The reader requests one available slot and checks that the
first or second slot is returned, accepting and idle, on every call.
Both outcomes must occur during the run. This tests live availability
without assuming every statement in a page shares one snapshot.

The private fixture contains one Holdem table per room. The owner can
see all rooms. Guest 1002 can see every thousandth room. Guest 1003 has
current grants to all remaining rooms (`valid_20`). Guest 1004 has a
mixture of expired and revoked invitations and the same current access
as guest 1002 (`stale_20`). Limits are one or 20 as indicated. At 1,000
and 10,000 placements the sparse guests see just one and ten results.

## Results

One warm-up after seeding and `ANALYZE` precedes 101 measured calls per
case, size and version. All 42 deterministic pairs matched by ordered IDs
and serialized response hash. The three concurrent pairs use the checks
above. In total 9,090 calls were timed inside `CatalogViews::search`.
Setup, connections, HTTP, authentication, response hashing and plans are
outside the timer. The host was shared with other validation work, so
absolute times and tail differences can vary with load.

Each cell shows baseline → current. Counts and additional peak PHP heap
bytes are medians. PDO rows count returned records across all batches,
excluding the writer. SQL counts prepared executions on the reader.
Latency columns give ordered samples 51, 96 and 100, in milliseconds.
The p99 is sensitive to a few slow calls at this sample size.

| Size | Case | SQL | PDO rows | Heap bytes | Median ms | p95 ms | p99 ms |
| ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| 1000 | mixed | 5 → 5 | 47 → 47 | 221848 → 137728 | 3.262 → 1.719 | 4.032 → 2.096 | 4.252 → 2.313 |
| 1000 | seats | 3 → 3 | 60 → 60 | 547424 → 253088 | 4.379 → 2.493 | 5.461 → 3.213 | 5.863 → 3.277 |
| 1000 | cards | 3 → 3 | 60 → 60 | 547136 → 252800 | 2.22 → 2.242 | 2.697 → 2.836 | 2.929 → 3.026 |
| 1000 | slot | 3 → 3 | 60 → 60 | 532096 → 236760 | 2.798 → 2.176 | 3.502 → 3.03 | 3.832 → 3.325 |
| 1000 | roulette | 3 → 3 | 60 → 60 | 533056 → 237720 | 2.769 → 2.454 | 3.685 → 3.173 | 3.79 → 4.811 |
| 1000 | busy_slot | 303 → 3 | 303 → 3 | 43608 → 33896 | 127.689 → 1.327 | 154.75 → 1.628 | 159.298 → 1.88 |
| 1000 | free_wheel | 303 → 3 | 303 → 3 | 43704 → 33816 | 117.779 → 1.664 | 134.803 → 1.924 | 146.252 → 1.987 |
| 1000 | mixed_busy | 8 → 3 | 100 → 60 | 431472 → 238488 | 8.79 → 2.88 | 13.245 → 3.77 | 14.346 → 4.042 |
| 1000 | slot_100 | 3 → 3 | 300 → 300 | 2652320 → 1128496 | 6.435 → 8.982 | 8.232 → 11.669 | 9.432 → 13.445 |
| 1000 | concurrent | 3 → 3 | 3 → 3 | 29608 → 33768 | 1.454 → 1.483 | 3.117 → 2.322 | 3.491 → 6.632 |
| 1000 | guest_1 | 3 → 4 | 3 → 3 | 31888 → 36016 | 0.975 → 1.12 | 1.371 → 1.545 | 1.48 → 1.835 |
| 1000 | guest_20 | 3 → 4 | 3 → 3 | 31888 → 36016 | 1.311 → 1.274 | 1.668 → 1.636 | 2.119 → 2.167 |
| 1000 | stale_20 | 3 → 4 | 3 → 3 | 31888 → 36016 | 1.262 → 1.303 | 1.536 → 1.652 | 2.248 → 1.908 |
| 1000 | valid_20 | 3 → 4 | 60 → 61 | 586360 → 268680 | 6.662 → 3.077 | 8.459 → 3.739 | 9.174 → 4.216 |
| 1000 | owner_20 | 3 → 4 | 60 → 60 | 586360 → 268616 | 2.328 → 3.18 | 3.218 → 3.921 | 3.543 → 5.063 |
| 10000 | mixed | 5 → 5 | 47 → 47 | 221848 → 137728 | 2.823 → 2.294 | 3.296 → 2.677 | 3.342 → 2.736 |
| 10000 | seats | 3 → 3 | 60 → 60 | 547424 → 253088 | 3.164 → 3.049 | 4.238 → 3.852 | 4.727 → 4.115 |
| 10000 | cards | 3 → 3 | 60 → 60 | 547136 → 252800 | 2.359 → 2.367 | 2.847 → 3.053 | 3.103 → 3.322 |
| 10000 | slot | 3 → 3 | 60 → 60 | 532096 → 236760 | 2.954 → 2.353 | 3.405 → 2.817 | 3.618 → 2.982 |
| 10000 | roulette | 3 → 3 | 60 → 60 | 533056 → 237720 | 2.371 → 2.387 | 3.247 → 3.051 | 3.466 → 3.511 |
| 10000 | busy_slot | 303 → 3 | 303 → 3 | 43608 → 33896 | 139.512 → 2.496 | 166.391 → 2.773 | 172.649 → 3.004 |
| 10000 | free_wheel | 303 → 3 | 303 → 3 | 43704 → 33816 | 138.839 → 1.952 | 159.349 → 2.436 | 166.388 → 4.121 |
| 10000 | mixed_busy | 8 → 3 | 100 → 60 | 431472 → 238488 | 5.21 → 4.035 | 7.271 → 4.655 | 7.78 → 5.219 |
| 10000 | slot_100 | 3 → 3 | 300 → 300 | 2652320 → 1128496 | 12.694 → 10.416 | 15.857 → 13.563 | 16.252 → 18.778 |
| 10000 | concurrent | 3 → 3 | 3 → 3 | 29608 → 33768 | 1.422 → 1.303 | 3.01 → 1.484 | 3.138 → 2.461 |
| 10000 | guest_1 | 3 → 4 | 3 → 3 | 31888 → 36016 | 1.096 → 1.485 | 1.553 → 1.82 | 1.642 → 1.918 |
| 10000 | guest_20 | 3 → 4 | 30 → 30 | 294168 → 151168 | 1.989 → 2.175 | 2.574 → 2.643 | 2.798 → 2.773 |
| 10000 | stale_20 | 3 → 4 | 30 → 30 | 294168 → 151168 | 1.715 → 1.958 | 2.386 → 2.936 | 2.585 → 3.181 |
| 10000 | valid_20 | 3 → 4 | 60 → 61 | 586360 → 268680 | 29.71 → 3.195 | 45.558 → 4.059 | 47.516 → 4.629 |
| 10000 | owner_20 | 3 → 4 | 60 → 60 | 586360 → 268616 | 2.419 → 2.864 | 2.956 → 3.789 | 3.253 → 4.227 |
| 100000 | mixed | 5 → 5 | 47 → 47 | 221848 → 137728 | 3.276 → 2.732 | 4.479 → 3.448 | 4.617 → 3.744 |
| 100000 | seats | 3 → 3 | 60 → 60 | 547424 → 253088 | 3.562 → 3.237 | 4.313 → 3.773 | 4.521 → 4.081 |
| 100000 | cards | 3 → 3 | 60 → 60 | 547136 → 252800 | 2.663 → 2.502 | 3.428 → 3.169 | 4.253 → 3.322 |
| 100000 | slot | 3 → 3 | 60 → 60 | 532096 → 236760 | 3.22 → 2.85 | 4.47 → 3.546 | 4.809 → 3.717 |
| 100000 | roulette | 3 → 3 | 60 → 60 | 533056 → 237720 | 3.204 → 2.711 | 4.546 → 3.322 | 5.589 → 3.941 |
| 100000 | busy_slot | 303 → 3 | 303 → 3 | 43608 → 33896 | 157.614 → 2.267 | 188.79 → 3.024 | 198.656 → 3.398 |
| 100000 | free_wheel | 303 → 3 | 303 → 3 | 43704 → 33816 | 162.506 → 1.829 | 189.149 → 2.389 | 193.184 → 3.169 |
| 100000 | mixed_busy | 8 → 3 | 100 → 60 | 431472 → 238488 | 7.175 → 3.675 | 8.884 → 4.157 | 9.585 → 4.275 |
| 100000 | slot_100 | 3 → 3 | 300 → 300 | 2652320 → 1128496 | 8.131 → 7.914 | 11.261 → 9.503 | 13.021 → 10.155 |
| 100000 | concurrent | 3 → 3 | 3 → 3 | 29608 → 33768 | 1.83 → 1.529 | 4.07 → 2.006 | 5.138 → 3.009 |
| 100000 | guest_1 | 3 → 4 | 3 → 3 | 31888 → 36016 | 1.468 → 1.656 | 1.651 → 2.376 | 2.144 → 2.412 |
| 100000 | guest_20 | 3 → 4 | 60 → 60 | 586360 → 268616 | 2.698 → 2.857 | 4.247 → 3.651 | 5.487 → 3.916 |
| 100000 | stale_20 | 3 → 4 | 60 → 60 | 586360 → 268616 | 2.76 → 2.973 | 4.554 → 3.886 | 5.516 → 4.044 |
| 100000 | valid_20 | 3 → 4 | 60 → 61 | 586360 → 268680 | 318.995 → 3.352 | 374.275 → 4.307 | 402.539 → 4.583 |
| 100000 | owner_20 | 3 → 4 | 60 → 60 | 586360 → 268616 | 3.561 → 2.93 | 4.928 → 3.535 | 5.784 → 4.567 |

## Plan checks and trade-offs

At 100,000 placements the busy slot plan used `engine_items` and 101
probes of `demo_engines_pkey` in the first statement. The engine and
instance key protects the lookup even when a wheel shares the slot's
local ID. The following statements loaded one room and one public
summary. Before filtering in SQL, 101 successive three-query batches
were needed. A rarer match farther down the order still costs more
index probes inside PostgreSQL. If availability changes during hydration,
the core may discard a candidate and fetch another batch. In concurrent
runs the reader executed three to six statements. The independent client
completed 12 commands per size in the baseline and eight per size in the
current run. These short runs check consistency under change and do not
measure sustained write throughput.

For the dense guest, the baseline candidate plan joined 99,900 matching
rooms and performed as many `room_items` probes before sorting. Its
top node reported 290,289 shared hits. The current probe visited 257
index entries using `current_grants` with seven shared hits. The main
query then needed just 20 ordered `profile_items` entries, 20 individual
grant checks and 181 shared hits. The probe adds one round trip to
authenticated requests. Median latency for a single sparse result at
100,000 rose by 0.188 ms. Ordering the probe by deadline keeps its scan
on the recipient and expiry index even for the guest with 100 live
invitations among thousands of expired or revoked ones. Its candidate
plan retained the 809 shared hits recorded in the earlier report.

The [previous comparison](TABLE-READS.md) showed a 47.6% rise in peak
memory for seat search when the first batch grew to 20 distinct rooms.
Streaming one decoded room at a time keeps the same 60 returned rows
and reduces the peak from 547,424 to 253,088 bytes, below the older
370,784-byte result. Very short pages still pay fixed statement and
iterator costs. The card-only page at 100,000 used 20 ordered engine
entries and 101 candidate query shared hits in both runs. Its median
fell by 0.161 ms. At 1,000 PostgreSQL joined 334 placements and sorted
the matches. Median latency rose by 0.022 ms and p95 rose by 0.139 ms.
These small differences do not establish a stable timing change.

The wide available slot page at 1,000 cost an additional 2.547 ms at
the median. Its hash join checked all 333 slots against the public
projection before sorting. At 10,000 and 100,000 the ordered plan stopped
early and median latency improved. Stored spectator columns also add
write cost to demo rounds. The measurements cover the stated data
distributions, page limits and warm local connections. They do not
establish remote database latency, HTTP capacity or production sizing.
