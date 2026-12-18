[![CI](https://github.com/p5ych0/gameLobby/actions/workflows/ci.yml/badge.svg)](https://github.com/p5ych0/gameLobby/actions/workflows/ci.yml) ![Coverage](https://img.shields.io/badge/coverage-92.91%25-brightgreen) ![Tests](https://img.shields.io/badge/tests-54_passed-brightgreen)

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

Upper quotas count reserved, active, suspended and draining placements. Operational
minima count active objects, including busy ones. Removing the last required object
requires pausing or closing the room first. A failed engine creation releases all
quota through rollback. Instance placement identities are unique and retained for audit.

Changing a busy item's terms saves pending conditions without changing its current
match. Incompatible items stop accepting new entrants. Waiting engines invalidate
consent and release holds through their adapter before another start. Removing a busy
item drains it; quota becomes free only after its engine reports completion of settlement.
`commands->synchronize` reconciles a background engine completion with the catalogue.

The host owns durable command receipts and authorization before replay. This core
rejects stale revisions; it does not claim that repeated commands are automatically
idempotent. A database adapter must implement cross-process locks, revision CAS and
unique placements. Engine execution cannot do external provider I/O inside a transaction.

## Extending engines and rules

Implement `EngineProvider` and `EngineInstance`. Register a trusted provider object,
not a client-supplied class name. Describe profiles with typed `FieldDefinition` domains,
units, shapes and explicit `EngineCapabilities`. Use `SpecValidator` for the common
intersection, then check additional engine-specific constraints in the provider.
Creation and restoration must return independent instances with durable identity.

Advertise actions with `ActionPurpose` so admission, preparation, gameplay and exit
remain distinguishable without catalogue branches for game names. `configure` and
`invalidateWaitingConsent` apply only to an idle engine. `requestClose` must keep active
play and settlement recoverable, returning `closed=true` only when no funds or game
remain unsettled.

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
