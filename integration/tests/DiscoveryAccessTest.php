<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Access\RoomAudience;
use P5ych0\GameLobby\Access\RoomInvitation;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use RuntimeException;

final class DiscoveryAccessTest extends IntegrationTestCase
{
    private const int NOW = 2000000000;

    private function seedRooms(): AccessContext
    {
        $s = $this->scenario;
        $s->seed(0);
        $s->room('friends');
        $s->add('a', profile: 'preferans-sochi', fields: ['hands' => 1], roomId: 'friends');
        $s->add('b');
        $s->open('friends');
        $s->open();

        return $this->app->players->access->current($s->first);
    }

    private function checkPage(AccessContext $actor, bool $private, int $now = self::NOW): void
    {
        $app = $now === self::NOW ? $this->app : new Application($this->app->unit->connection(), new Clock($now));
        $audience = new RoomAudience($actor, $now);
        $store = new PgCatalogStore($app->unit);
        $filter = new ItemFilter(engine: 'cards', available: true, freeSeats: 1);
        $room = $private ? 'friends' : 'mixed';
        $item = $private ? 'a' : 'b';
        $lobby = new LobbyId('demo-lobby');
        self::assertSame([$room], array_keys($store->rooms($lobby, null, 1, $audience)));
        self::assertSame([$item], array_keys($store->items($filter, null, 1, $audience)));
        $views = $app->lobby->views;
        self::assertSame($room, $views->rooms($actor, $lobby, limit: 1)[0]->id->value);
        self::assertSame($item, $views->search($actor, $filter, limit: 1)[0]->id->value);
        self::assertSame('b', $views->search($actor, $filter, new ItemId('a'), 1)[0]->id->value);
        self::assertSame([], $views->search($actor, $filter, new ItemId('b'), 1));
    }

    public function testPrivateRoomsAreFilteredBeforeLimitForBothKindsOfPage(): void
    {
        $owner = $this->seedRooms();
        $this->checkPage($owner, true);
        $this->checkPage(AccessContext::spectator(), false);
        $this->checkPage(AccessContext::verified('1002', 'device', true, ['managedRooms' => ['friends']]), true);
        $this->checkPage(AccessContext::verified('1002', 'device', true, ['managedRooms' => ['other']]), false);
    }

    public function testRecipientRevocationAndExpiryMustMatchOneInvitation(): void
    {
        $owner = $this->seedRooms();
        $guest = $this->app->players->access->current($this->scenario->second);
        $room = $this->app->lobby->views->room(new RoomId('friends'), $owner);
        $rooms = $this->app->lobby->rooms;
        $room = $rooms->invite($room->id, $room->revision, $owner, new RoomInvitation('other', '1003', self::NOW + 60));
        $room = $rooms->invite($room->id, $room->revision, $owner, new RoomInvitation('old', '1002', self::NOW + 40));
        $room = $rooms->invite($room->id, $room->revision, $owner, new RoomInvitation('new', '1002', self::NOW + 10));
        $rooms->revoke($room->id, $room->revision, $owner, 'old');
        $this->checkPage($guest, true, self::NOW + 9);
        $this->checkPage($guest, false, self::NOW + 10);
    }

    public function testRolledBackInvitationDoesNotSurviveInDiscovery(): void
    {
        $owner = $this->seedRooms();
        $guest = $this->app->players->access->current($this->scenario->second);
        $room = $this->app->lobby->views->room(new RoomId('friends'), $owner);
        $this->reject(function () use ($room, $owner, $guest): void {
            $this->app->unit->run(function () use ($room, $owner, $guest): void {
                $this->app->lobby->rooms->invite($room->id, $room->revision, $owner, new RoomInvitation('new', '1002', self::NOW + 10));
                $this->checkPage($guest, true);
                throw new RuntimeException('Roll back the grant.');
            });
        }, RuntimeException::class);
        $this->checkPage($guest, false);
    }
}
