<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use InvalidArgumentException;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Access\RoomAudience;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Policy\Unit;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;
use PHPUnit\Framework\TestCase;

final class CatalogPageTest extends TestCase
{
    public function testAudienceUsesOnlyStringRoomClaimsAndNeverGrantsAccessFromMalformedClaims(): void
    {
        $actor = AccessContext::verified('42', 'phone', true, ['managedRooms' => [1, '02', false]]);
        self::assertFalse($actor->manages('other', '1'));
        self::assertTrue($actor->manages('other', '02'));
        self::assertSame(['02'], (new RoomAudience($actor, 100))->managedRooms);
        $stranger = AccessContext::verified('43', 'phone', true, ['managedRooms' => 'friends']);
        self::assertFalse($stranger->manages('other', 'friends'));
        self::assertSame([], (new RoomAudience($stranger, 100))->managedRooms);
    }

    public function testHiddenRoomsAndItemsDoNotConsumeTheFirstVisibleSlot(): void
    {
        $s = new LobbyScenario();
        $s->room('friends', $s->policy('friends'));
        $s->add('a', profile: 'preferans-sochi', room: 'friends');
        $s->add('z');
        $s->add('b');
        $s->open();
        $s->open('friends');
        $viewer = AccessContext::spectator();
        $views = $s->app->views;
        $first = $views->search($viewer, limit: 1);
        self::assertSame('b', $first[0]->id->value);
        $second = $views->search($viewer, after: $first[0]->id, limit: 1);
        self::assertSame('z', $second[0]->id->value);
        self::assertSame([], $views->search($viewer, after: $second[0]->id, limit: 1));
        self::assertSame([], $views->search($viewer, new ItemFilter(profile: 'preferans-sochi')));
        $room = $views->rooms($viewer, new LobbyId('lobby-1'), limit: 1)[0];
        self::assertSame('mixed', $room->id->value);
        self::assertSame(2, $room->itemCount);
        self::assertSame([], $views->rooms($viewer, after: $room->id));
        self::assertSame([], $views->rooms($s->owner, new LobbyId('other')));
        $s->room('empty', $s->policy('friends'));
        self::assertSame([0, 1, 2], array_column($views->rooms($s->owner), 'itemCount'));
    }

    public function testFiltersRespectDeclaredCapabilitiesIncludingTheZeroSeatBoundary(): void
    {
        $s = new LobbyScenario();
        $s->add('slot', 'slot', 'classic');
        $s->add('wheel', 'roulette', 'european');
        $s->add('table');
        $s->open();
        $viewer = AccessContext::spectator();
        $views = $s->app->views;
        self::assertCount(3, $views->search($viewer));
        self::assertSame([], $views->search($viewer, new ItemFilter(engine: 'slot', freeSeats: 0)));
        self::assertSame([], $views->search($viewer, new ItemFilter(profile: 'classic', freeSeats: 1)));
        $stake = new ItemFilter(engine: 'roulette', entryAmount: 10, entryUnit: Unit::WholeChips);
        self::assertSame([], $views->search($viewer, $stake));
        $seats = $views->search($viewer, new ItemFilter(available: true, freeSeats: 0));
        self::assertCount(1, $seats);
        self::assertSame('table', $seats[0]->id->value);
        self::assertSame([], $views->search($viewer, new ItemFilter(available: false, freeSeats: 0)));
    }

    public function testInvalidEngineIdCannotBeTruncatedByStorage(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ItemFilter(engine: "cards\0other");
    }

    public function testEmptyPageSizeCannotLoop(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new LobbyScenario())->app->views->search(AccessContext::spectator(), limit: 0);
    }

    public function testUnboundedPageIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new LobbyScenario())->app->views->rooms(AccessContext::spectator(), limit: 101);
    }
}
