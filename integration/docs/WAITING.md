# Waiting seats and active participation

## Transactional scheduling

The PostgreSQL adapter records one maintenance row per occupied waiting,
running or paused table. Seat writes project the earliest relevant reservation
or disconnect deadline. An active match ignores waiting holds and already
processed timeouts. The next check also considers the latest unrevoked
invitation per seated recipient. Access changes wake affected tables in
the same transaction as profile status, delegation, room visibility or
invitation changes. The SQL projection only schedules a check. Under the
domain locks the service decides which seats can stay and which game
timeouts are legal. The command layer enforces access even before that check.

The host calls `WorkSchedule::claim` outside a business transaction.
An unchanged maintenance job calls `checked` with the wall-clock second
sampled before checking access. An expiry crossed while publishing the
acknowledgement stays due. Each write invalidates the prior token, so an old
worker cannot erase a new wake-up or back off a newer attempt. Rows with
no imminent deadline get a staggered safety check after 30 to 60 minutes.
These checks assume the durable schedule is intact. Deleting schedule
rows manually requires rebuilding the projection from the business data.

The same baseline projects the existing settlement and transfer records
onto the indexed schedule. Delivery leases and completion remain part of
the player outbox. A handler needs a fresh connection per job and must
recheck state after locking. The companion GameOctane worker is a host
example. No scheduler runs inside any domain package.

## Direct host invocation

Given a request-scoped integration application and the `friends` room from
`WaitingGuestCleanupTest`, the host can run this job after the second player's
invitation expires.

```php
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Storage\CatalogRepository;

$catalogue = new CatalogRepository(new PgCatalogStore($app->unit));
$maintenance = new TableMaintenance($app->cards->runtime, $catalogue);
$maintenance->expire(new ItemId('preferans'));
```

Seats 1 and 3 stay occupied but lose their ready flags. A replacement with
current admission may take seat 2. All three players must confirm again.
Repeating the job without further changes preserves both revisions.

The job locks the room, placement and engine table, then the relevant funding
accounts and participant profiles. It uses the same room access check as start.
A second valid invitation, ownership or a current management claim keeps a seat
eligible for an active profile. A due hold or disconnect deadline still takes precedence. A live
`profile_reserved` hold is returned once on access loss. An already expired
hold is recorded as expired. The roster, balances, journal, history, public
listing and item revision commit together. A failed write rolls all of them back.

Room-wide configuration and closure prelock the accounts of every waiting
`profile_reserved` seat before any participant profile, including seats whose
old hold was released for reconfirmation. Nested table operations acquire those
same account locks even without a current hold. Omitting them from the room-wide
set would invert account/profile order against a concurrent top-up. The
`RoomAccountLockTest` regression synchronizes real independent connections at
that boundary and requires both commands to complete without a deadlock.

The job operates as the system and returns no private view. Once a match
starts, invitation expiry alone cannot remove a participant. Explicit
revocation still follows the separate active-session suspension protocol.
See `WaitingAccessTest` for concurrent starts, competing maintenance workers,
rollback, receipt replay and the two chip funding modes.

## Profile suspension and closure

`Active` allows normal play subject to the room, controller and model rules.
`Blocked` suspends player commands and private response replay immediately.
The next maintenance pass releases an ineligible waiting seat. In a running
or paused match it disconnects a connected participant as the system. It
keeps the existing match, seats and activated reserves. The grace period
starts at that disconnect. Repeated passes preserve the first deadline.
At expiry the model can act or finish the game. Without a timeout action,
Holdem pauses until the profile is active again and all disconnected players
have reconnected. A fresh room grant may also be necessary after revocation.

An administrator can restore access to recover a protected game.

```php
use P5ych0\GamePlayer\Profile\ProfileStatus;

$app->players->profiles->changeStatus($player, ProfileStatus::Active);
```

The player reconnects through the normal authenticated command gateway.
The system never chooses a fold or returns a protected buy-in just because
a profile is blocked. If an operator cannot restore access and the game has
no timeout rule, the match stays paused for review. The operator must resolve
it through the model's rules before closing the profile.

The terminal `Closed` transition refuses unfinished games, pending match
settlement, live demo rounds and all waiting seats. Block temporarily or
leave voluntarily, wait for cleanup, settle pending transfers and withdraw
any redeemable balance with explicit authorization before retrying closure.
A refusal changes no account, ledger entry, grant or profile status.
For the slot and roulette demonstrations, blocking hides participation and
freezes the round. Reactivate the profile to collect or resolve it. The system
may complete an already scheduled settlement while its owner is blocked.
See `ProfileLifecycleTest`, `BlockedMatchRecoveryTest` and `DemoContinuationTest`.

## Owner and manager responsibilities

Close each owned room through the management command, including drafts
and paused rooms. This also releases pre-game holds. Active placements
drain under the frozen match terms. Any outstanding card table, draining
placement or occupied seat prevents final profile closure, even with a
zero personal balance. The same condition covers a Blackjack owner who
is outside the playing roster. A linked treasury profile must also stay
open while any of its Blackjack tables is live. The treasury is a separate
identity managed by the host. Closing the personal profile never moves or
disables treasury funds.

An empty lobby is a historical namespace. After closure its owner can
neither add rooms nor create a new lobby. Registration of a lobby, room
or table rechecks the locked owner profile. A delegated room manager
cannot start an owner-only game or take ownership. Their own closure
removes their effective claims without closing the owner's room.
The gateway checks the current profile and authority before publishing a
command result or replaying a receipt. A failed authority check rolls back
the whole operation.

See `ClosedOwnerAdmissionTest` and `OwnershipLifecycleTest` for the
registration race, treasury guards, rollback and restart scenarios.
