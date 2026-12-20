![Coverage](https://img.shields.io/badge/coverage-92.43%25-green) ![Tests](https://img.shields.io/badge/tests-124_passed-brightgreen)

# PostgreSQL integration reference

See [verified tests, coverage and runtime boundaries](docs/VERIFICATION.md).

This local application composes the independent CardGames, GamePlayer and GameLobby
packages. No framework is required. The slot, roulette and payment providers are test
implementations: they demonstrate independent state and extension contracts, not real
money processing or certified wagering rules.

## Requirements and isolated commands

Use PHP 8.5, PHPUnit 13, PDO PostgreSQL, JSON, mbstring, DS 2 and process support.
Docker Compose supplies the pinned PHP image and a disposable PostgreSQL 17 service.
Keep the projects in this layout:

```text
~/Work/cardgames
~/Work/gamePlayer
~/Work/gameLobby/integration
~/Work/bonus-manager/packages/p5ych0/carddeck
```

From `~/Work/gameLobby/integration`:

```bash
bash scripts/check.sh
bash scripts/coverage.sh
bash scripts/demo.sh
bash scripts/check.sh benchmark
bash scripts/check.sh catalog
```

The `benchmark` mode measures personal balance history. The `catalog` mode
measures mixed card, slot and roulette pages, free seats without an engine
filter, individual engines, sparse guest access, stale and dense invitations,
owner access, rare availability and concurrent reads during slot play.
At 1,000, 10,000 and 100,000 placements each output JSON line includes
101 samples per case and separate query plans. See [results and query plans](docs/CATALOG-BENCHMARK.md).

Each command creates a uniquely named Compose project with temporary PostgreSQL
storage and no published database port. It applies `schema.sql` only after proving
that the isolated test database is empty. Cleanup removes that run's containers and
temporary database. The scripts do not accept a production DSN. There are no migrations.

The scripts copy the packages to a fresh workspace, then run `composer validate
--strict`, install the included development dependency lock and check platform
requirements. The `check` command runs lint, the 300/40/import/type/state rules, 20
checker mutation fixtures and PHPUnit. Local path repositories use development
branches; no tagged release or migration is required.

If CardDeck is checked out elsewhere, set `CARDDECK_SOURCE` to its directory. Other
source overrides are `CARDGAMES_SOURCE`, `GAMEPLAYER_SOURCE` and `GAMELOBBY_SOURCE`.
They change read-only source mounts, not database destinations.

## Demonstration

The coverage command builds PCOV 1.0.12 on the same pinned PHP image and preserves
Clover, JUnit, summary and HTML artifacts under `coverage/run-*/`. It covers this
application's source; each core package has its own coverage gate. Coverage from
separate race-child PHP processes is not merged into this report.

`examples/demo.php` creates two profiles with 1500 whole chips each. Both reserve 600
at physical seats 2 and 5. Holdem uses a house dealer, uniform shuffle, no cut, 5/10
blinds and one hand. The button player folds, producing final stacks 595/605.
Settlement produces 1495/1505 available chips and no outstanding play reserves.
Withdrawing 100 from the first profile leaves 1395/1505. The final action, settlement
and provider delivery are replayed without duplicating money or participation history.

Output uses GamePlayer's exact CHIP units, **two units per whole chip**. Therefore
the final available values are 2790 and 3010. No float or implicit asset conversion
participates in the accounting.

## Application boundary

Holdem supports a scalar `buyInChips` with `stackPolicy: fixed_stack` or an interval
`buyInChips: {min: 400, max: 1000}` with `stackPolicy: individual_buy_in`.
The entire interval must fit the room policy. Each individual-mode `join` supplies
an integer `buy_in`; that amount is reserved, frozen into the session's typed
initial stack map and recorded in participation history. Missing choices and
out-of-range values cannot create seats or move money.

`tests/IndividualBuyInTest.php` exercises 400/750/1000 through PostgreSQL adapters,
restoration in another application instance, all-in settlement, exact 2150-chip
conservation and repeated settlement. Game-model tests use scripted decks for
multiple side pots, tied hands, uncalled refunds, net rankings, busted players
and button rotation.

Instantiate `Application` for each request or job with one database connection. The
same `PgUnit` implements all three transaction interfaces. Nested services use
savepoints and never commit their caller's work. Provider calls occur only after the
outer transaction commits, using GamePlayer's durable transfer outbox.

The host authenticates credentials and supplies a verified `PlayerContext`. Current
profile status and server-assigned claims are loaded by `HostAccess`; request JSON
cannot grant roles or club membership. CLI identities in the demo are local fixtures,
not an authentication protocol for a web server.

For example, an engine command carries `CommandKind::Engine`, an item target, expected
item and engine revisions, an optional current session ID, and arguments containing
`instanceId`, `action` and engine-specific `arguments`. Joining uses the `join` action
with a physical seat and a nullable invitation. Playing uses `act`, the game action,
its current session revision and its typed input arguments. `Demo/Scenario` shows the
complete executable construction sequence.

`CommandGateway` checks current authorization before receipt lookup. Receipts are
unique by actor, target and command ID. Exact replays precede stale-revision checks;
changed bodies conflict. Responses are controller-bound, and a replaced controller
cannot retrieve a cached private view. A newly authenticated device can read a
redacted summary and explicitly reconnect before seeing its hand.

Locks follow room, item, table, session, sorted account keys and reservation scopes.
Only funding operations lock accounts; an ordinary game move locks the relevant
profile and game state. Multi-table room changes prelock accounts and then
profiles in sorted order. Database constraints also enforce physical seat/player identity,
open reservation identities, command receipts and final match results.

Private sessions are compact JSON stored as exact `text` bytes with separate indexed
identity and revision metadata. No `jsonb` rewrite can reorder their keys. Public
views and test diagnostics never include a private checkpoint, RNG state or provider
payload. Tests compare private persistence through hashes.

## Recovery and extensions

A terminal move atomically stores `settling`, its validated `SettlementPlan`, a durable
settlement job and the command receipt. `SettlementWorker` records all player/house
returns, final histories, closed reserves, table completion and job completion in one
transaction. Match identity makes settlement idempotent even under a different command
key. Failed payouts leave the original job and reserves recoverable.

`CardGamesProvider` maps its typed descriptors and commands to `TableService`. Its
schema derives game options from registered CardGames modules. Another engine supplies
its own `EngineProvider`/`EngineInstance` and joins the same unit of work. Slot and
roulette adapters have separate schemas, actions and PostgreSQL state; neither adds
branches to GameLobby's core.

Register another trusted top-up/withdrawal provider in `PlayerServices`. It must return
fully correlated typed results and support status lookup. `DemoProvider` illustrates
success, refusal, pending results, outages and timeouts after a durable remote effect.
The demo uses the full operation ID as the provider reference. It is the
provider's unique primary key and already fits the 128-byte UTF-8 limit.
Conflicting requests with this ID fail the fingerprint check. Concurrent
resolution updates only a pending remote result. A lost reply or outage
keeps the withdrawal reserved until status reconciliation. The delivery
outbox persists the next eligible time and caps failure delays at 900 seconds.
Incoming real callbacks require signature/authenticity verification before creating
`VerifiedProviderEvent`.

The demo CHIP asset is withdrawable. Profile closure checks indexed
pending transfers and every owner account in the profile transaction.
Complete play, release any waiting holds and reconcile pending transfers
before requesting closure. A positive balance, including a late credit
or a returned withdrawal, requires an explicit payout before closure.
The host must restore an eligible blocked profile to active for a new
withdrawal. Repeated closure requests never transfer funds. See
[profile recovery](docs/WAITING.md) for the additional host checks. Before
resuming service after a restore, run the
[offline database consistency checks](docs/PLAYER-READS.md#verifying-a-restored-database-before-opening-the-service).

Do not register `Application`, a live `PgUnit`, authenticated contexts or mutable game
instances as Octane singletons. Connections and adapters are request/job scoped. The
unit rejects cross-process, cross-Fiber and cross-Swoole-coroutine access to an active
transaction. Actual Laravel Octane deployment is not part of these local tests.

`continuous_table` is intentionally unavailable. A persistent placement can accept a
new fixed roster only after its current match is fully settled.

Before starting a card match, the gateway checks every occupied seat against the
current room invitations and host permissions while holding the room, item and
participant locks. Revoked or expired guest access rejects the entire start.
The owner also loses the `start` action in the table view, item view and action
list as soon as a seat loses access. For a changed individual buy-in interval,
an out-of-range choice permits leaving and rejoining with a valid contribution.
The player cannot confirm the old contribution.

The hosted table projection checks room admission for `join`, `ready`,
`unready` and `start`. The same predicate runs again during execution.
Pausing a room suspends these actions. Leaving and completing a live match
remain possible. Reopening recalculates the offers using current terms,
authority and seat deadlines. The item detail serializes the hosted action
list, including controller recovery. Public listings carry no private actions.
See [owner and manager responsibilities](docs/WAITING.md#owner-and-manager-responsibilities)
for profile closure and the separate treasury.

### Public reads and house funding

See [catalogue queries and the Blackjack bank](docs/TABLE-READS.md) and
[private history, reserves and outbox queries](docs/PLAYER-READS.md).
Provision and fund `HouseAccount::forOwner($ownerId)` before a reserved
Blackjack start. A missing, inactive or underfunded house profile suppresses
the start offer. The gateway rechecks the bank under the same account and
profile locks used for activation. Only the host may assign this identity. Use the individual
item endpoint for private views. Discovery returns a shorter public card summary.

### Participation and settlement boundaries

Schedule `TableMaintenance::expire` for occupied waiting, running and paused
tables, including public tables without a timer. It detects profile blocks
and rechecks waiting access after an invitation expires, a grant is revoked
or visibility changes. See [profile and seat recovery](docs/WAITING.md).

After start, an expired guest or an existing participant in a newly private room
can use the item ID to read their current match. Include its exact `sessionId` for
`act`, `ready-next`, `disconnect`, `reconnect` and `leave`. All current controller,
profile and legal action checks apply. Active projections omit prior matches.
Stored responses require the same authorization on replay. Room search and new
admission remain unavailable without a current grant. The slot and roulette
examples also allow the participant to finish their current round only.

Revoking the last effective invitation in a private room disconnects an active
card participant and suspends access to that session in one transaction. A second
valid invitation or independent room authority preserves access. At the deadline,
`TableMaintenance::expire` invokes the model timeout. Models without a timeout
rule pause with funds intact. A manager can issue a fresh invitation so the
participant can reconnect and finish. The demo engines have no timeout rule
and require renewed permission to finish a revoked round.

Waiting-seat disconnection and reservation expiry have separate deadlines.
A 120-second disconnect releases a still-valid hold. At 600 seconds an expired
hold is recorded as expired. Both timer processing and reconnect apply the
deadline before letting a controller take the seat. A reconnect after a waiting
deadline returns the updated table with the seat removed. A maintenance run that
finds no due deadline or lost access leaves both table and item revisions intact.
Card maintenance checks the placement engine before loading a table because
separate engines can use the same instance ID. The PostgreSQL adapter keys
slot and roulette records and transaction locks by engine and instance.
Removing a placement closes the selected engine and preserves its record.
An active round drains first. A card table sharing the local ID remains independent.

For example, two connected players who joined at time T and confirmed their
stakes can start at T+599 with the default hold duration. At T+600, before
the worker runs, the item view and command list both omit `start` and the
expired seats' `ready` and `unready` actions. Reads do not release funds.
Leave or wait for cleanup, then join again to reserve a fresh stake. Changing
devices never extends the deadline. See `ConnectedHoldDeadlineTest`.

Use `CommandKind::RemoveItem` with current room and item revisions to close a
placed table. Direct engine `close` is unavailable. Removal checks quotas and
discards deferred configuration. An active match settles on its frozen terms
before the placement disappears. See `RemovalSettlementTest`,
`FundedTableBoundaryTest`, `StartAuthorizationTest` and `MatchRaceTest`.

Trusted hosts may inject a `TableRegistryFactory` into `Application` to supply
model variants with `HandlesTimeout` and `HandlesCancellation`. Expiry and owner
cancellation use those rules and atomically schedule terminal settlements. See
`tests/TimeoutSettlementTest.php` for exact payouts and failure recovery. The
catalogue schema continues to constrain the admitted profiles and options.
A wrapper must implement `RefundableBeforePlay` and delegate to its game if it
permits pre-play refunds. An initial deal may already have crossed the boundary
at session revision zero. A custom cancellation policy is a trusted rules
decision. The example's forced fold is specific to the test model.

The separate sibling [Octane verification host](https://github.com/p5ych0/gameOctane) installs
this application as a dependency and tests real HTTP worker reuse and restart.
