[![CI](https://github.com/p5ych0/gameLobby/actions/workflows/ci.yml/badge.svg)](https://github.com/p5ych0/gameLobby/actions/workflows/ci.yml) ![Coverage](https://img.shields.io/badge/coverage-93.45%25-brightgreen) ![Tests](https://img.shields.io/badge/tests-69_passed-brightgreen)

# GameLobby

Independent PHP room policies and a transactional engine catalogue. The core has no
dependency on CardGames, GamePlayer, a web framework, or a particular game's rules.
This development package is available from GitHub without a tagged release.

## Requirements and installation

PHP 8.5+, JSON and mbstring. Development checks use PHPUnit 13 and nikic/php-parser;
Docker Compose provides the pinned PHP image, required extensions and PCOV.

Clone `https://github.com/p5ych0/gameLobby.git`. To install into another Composer project:

```bash
composer config repositories.gamelobby vcs https://github.com/p5ych0/gameLobby.git
composer require p5ych0/gamelobby:dev-main
```

Local development can instead register a path repository pointing to `../gameLobby`.
For this checkout:

```bash
composer install
composer validate --strict
composer check
bash scripts/check.sh
bash scripts/coverage.sh
php examples/catalog.php
```

The last command uses development contract fixtures and does not contact a payment
provider. `examples/mixed.json` and `examples/friends.json` are executable policy inputs.
The integration application has its own dependencies, database and checks under
`integration/`; the core remains usable independently.

## Composition and requests

Compose `LobbyApplication` with a `CatalogStore`, immutable `EngineRegistry`,
`RuleRegistry` and clock. Every engine adapter must return the **same transaction
object** as the catalogue store. `MemoryStore` supports an enlisted in-memory engine
adapter; it does not provide process-safe database locking.

The host authenticates the actor and constructs `AccessContext::verified`. Its player
status, controller identity and claims must come from trusted storage, never request
arguments. A room administrator does not become a player or obtain anyone's private view.

Typical flow:

1. `rooms->createLobby` and `rooms->create` establish ownership and a draft room.
2. `items->add` validates a typed `ItemSpec`, reserves quota, creates an independent
   engine instance and publishes its placement in one transaction.
3. `rooms->open` checks operational minima and required rules.
4. `views->search` returns only visible placements; `commands->actions` returns the
   current actor's permitted actions.
5. `commands->execute` accepts an `AuthorizedCommand` with the instance ID and engine
   revision, plus the placement's expected revision. The engine rechecks its own rules.

For example, a Holdem item in `mixed` selects `buyInChips: 600` and may declare
`players: [2, 3, 4, 5, 6]`. Its entry amount is separate from `smallBlindChips`,
`bigBlindChips` and Blackjack's `baseBetChips`. Explicit values outside policy fail with
`PolicyViolation::reason` and `PolicyViolation::path`; they are never silently clamped.
Absent defaults can be narrowed to the effective policy domain.

Intervals are inclusive. Discrete sets retain exact types. Units belong to field
metadata, so half-chip and whole-chip constraints cannot accidentally intersect.
Private rooms use targeted, expiring and revocable identity-bound invitations.
No bearer token or client-supplied role grants room access.

## Lifecycle and concurrency

Stores with concurrent writers can implement `PlacementReader` to project a
placement, its room and the engine response in one consistent read. Both
`views->item` and `commands->actions` use this capability. Each call has its own
read scope. Keep engine projections free of side effects because the store may
retry them. A displayed action grants no rights to a later command.

Upper quotas count reserved, active, suspended and draining placements. Operational
minima count a busy item only if the catalogue allows future entry under its
current terms or has validated pending terms. When a change conflicts with pending terms, the
quota check excludes that item even if its current terms would still qualify.
For example, if a table with a 600-chip buy-in has a pending buy-in of 750,
lowering the room maximum to 700 can fail the minimum. Set compatible pending
terms first, pause the room or add a suitable replacement. The check runs when
changing policy so an unmet minimum cannot roll back a later payout. A failed
engine creation rolls back its quota.
Instance placement identities are unique and retained for audit.

Changing a busy item's terms saves pending conditions without changing its current
match. Incompatible items stop accepting new entrants. Waiting engines invalidate
consent and release holds through their adapter before another start. Removing a busy
item discards pending conditions and starts draining. The placement still counts
toward the upper quota until settlement. An engine reporting a closed item through
`ItemView::closed` cannot be reconfigured by background synchronization.
`commands->synchronize` reconciles a background engine completion with the catalogue.

An adapter can implement `SessionAccess` for sessions that outlive room admission.
After ordinary invitation expiry or a room becoming private, a verified active
participant can still read their current item and complete that session. The
engine supplies its scoped projection and permitted actions. Commands must carry
the exact session ID. Room views, search, other items and new admissions still
require current room access. Explicit revocation of the last effective grant
suspends continuation until managed recovery. A fresh invitation clears that
participant's suspension. Engines without this capability require room access
at every step.

The host owns durable command receipts and authorization before replay. This core
rejects stale revisions; it does not claim that repeated commands are automatically
idempotent. A database adapter must implement cross-process locks, revision CAS and
unique placements. Engine execution cannot do external provider I/O inside a transaction.

## Reading catalogue pages

`CatalogViews::rooms` and `CatalogViews::search` return up to 20 visible
results by default. Choose a limit from 1 to 100 and pass the final returned
`RoomId` or `ItemId` as the exclusive `after` cursor for the next request.
Keep the same filter. IDs sort in byte order, including numeric strings.
A short page ends traversal. Access and current terms are checked again on
each page. The [catalogue example](examples/catalog.php) reads two pages
as a spectator with a private item ahead of the first visible item.

Storage adapters implement the final optional `?RoomAudience $audience = null`
parameter on both `CatalogStore::rooms` and `CatalogStore::items`. It carries
the verified player ID, explicit managed room IDs and check time. PostgreSQL
prefilters by these fields before applying the page limit. The memory store
can return broader batches. The core always enforces current room access.
An ongoing match can allow personal continuation without making the room
discoverable. Internal quota and lifecycle reads remain unfiltered.

`CatalogStore` supplies ordered candidate reads, bulk room lookup and grouped
counts. `roomsById` supplies an iterable keyed by room ID so SQL adapters can
stream one decoded room at a time during hydration.
An engine can implement `PublicListings` for batched public summaries.
The fallback uses a spectator view. A free-seat filter (even zero) requires
the provider's `seats` capability. An entry filter requires `entryAmount`.
When one registered engine can match, discovery narrows the candidate
query to its ID. When several qualify the typed filter still checks every
result. Unknown or incompatible filters return an empty page.

Use `item` with the verified actor for
private gameplay. The [PostgreSQL implementation](integration/docs/TABLE-READS.md)
demonstrates this split and includes measurements.

## Extending engines and rules

Implement `EngineProvider` and `EngineInstance`. Register a trusted provider object,
not a client-supplied class name. Describe profiles with typed `FieldDefinition` domains,
units, shapes and explicit `EngineCapabilities`. Use `SpecValidator` for the common
intersection, then check additional engine-specific constraints in the provider.
Creation and restoration must return independent instances with durable identity.
Use the pair `(engineId, instanceId)` for placement uniqueness, storage, locks,
updates and removal. Two engines can share a local instance ID. An item ID
identifies the placement, including its engine, within the catalogue.

Advertise actions with `ActionPurpose` so admission, preparation, gameplay and exit
remain distinguishable without catalogue branches for game names. `configure` and
`invalidateWaitingConsent` apply only to an idle engine. `requestClose` must keep active
play and settlement recoverable, returning `closed=true` only when no funds or game
remain unsettled.

Only active owners and authorized active managers can change a room.
`ItemStatus::admits` combines the room state, current placement state and
placement admission flag. It applies to Enter, Prepare and Start. Capacity
belongs to the engine. A full table can offer Prepare while the placement
reports no available seat. Pausing a room leaves legitimate exit and play
actions available. The command transaction repeats authorization under
the room and placement locks.

Implement `Rule` for an extra typed requirement, select its property or player scope,
and register it in `RuleRegistry`. The tested `ClubMembershipRule` demonstrates a
server-verified club claim. Rules are checked at open, add, configure, entry, start
and the relevant action. Current matches retain their agreed rule set.

## Long-lived workers and verification

Create request/job-scoped transaction objects, database connections and adapters.
Do not retain an authenticated actor, an engine instance, a unit of work or an open
transaction in an Octane singleton. Stateless descriptors and rule definitions may
be shared if their implementations are immutable. Core objects retain no mutable
static or global state. The in-memory adapter rejects access from another Fiber while
a transaction is open. These tests do not constitute an Octane/Swoole deployment test.

`AGENTS.md` defines 300 physical lines per PHP file, 40 per method/function/closure,
explicit imports including builtins, typed APIs, strict comparisons and transactional
ownership. The checker has 20 negative mutation fixtures. PCOV reports line coverage,
not branch coverage. See `docs/VERIFICATION.md` for actual local results.

Memory adapters identify transaction owners by process, Swoole coroutine and PHP
Fiber. They reject cross-owner reads, writes and nested operations while a
transaction is active. Continue to construct adapters per request or job; this
defensive guard does not make a shared mutable Octane singleton appropriate.
