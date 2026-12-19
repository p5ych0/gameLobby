# Waiting seats in private rooms

The host schedules maintenance for every occupied waiting card table, including
score-only and practice tables with no reservation timer. Schedule a pass after
a revoke or a change of visibility and at invitation expiry. A periodic sweep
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
eligible. A due hold or disconnect deadline still takes precedence. A live
`profile_reserved` hold is returned once on access loss. An already expired
hold is recorded as expired. The roster, balances, journal, history, public
listing and item revision commit together. A failed write rolls all of them back.

The job operates as the system and returns no private view. Once a match
starts, invitation expiry alone cannot remove a participant. Explicit
revocation still follows the separate active-session suspension protocol.
See `WaitingAccessTest` for concurrent starts, competing maintenance workers,
rollback, receipt replay and the two chip funding modes.
