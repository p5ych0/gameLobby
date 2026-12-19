# Waiting seats and active participation

The host schedules maintenance for occupied waiting, running and paused card
tables, including public, score-only and practice tables with no reservation
timer. Schedule a pass after a profile status change, a revoke, a visibility
change and at invitation expiry. A periodic sweep
can recover missed work. The library provides the operation. The host controls
its cadence and the delay until an inaccessible seat is returned to the pool.
The start check and private access checks apply immediately, even before a pass.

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
settlement and live demo rounds. A waiting seat can be cleaned after closure.
For the slot and roulette demonstrations, blocking hides participation and
freezes the round. Reactivate the profile to collect or resolve it. The system
may complete an already scheduled settlement while its owner is blocked.
See `ProfileLifecycleTest`, `BlockedMatchRecoveryTest` and `DemoContinuationTest`.
