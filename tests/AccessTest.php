<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Access\RoomInvitation;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\Unit;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;
use P5ych0\GameLobby\Tests\Support\LobbyTestCase;

final class AccessTest extends LobbyTestCase
{
    public function testPrivateRoomDoesNotLeakThroughSearchOrCounts(): void
    {
        $s = new LobbyScenario();
        $s->room('friends', $s->policy('friends'));
        $s->add('public');
        $s->add('private', profile: 'preferans-sochi', room: 'friends');
        $s->open();
        $s->open('friends');
        $stranger = AccessContext::verified('42', 'device', true);
        self::assertCount(1, $s->app->views->rooms($stranger));
        self::assertCount(1, $s->app->views->search($stranger));
        $this->reject(fn (): mixed => $s->app->views->item(new ItemId('private'), $stranger));
        $this->reject(fn (): mixed => $s->app->views->room(new RoomId('friends'), $stranger));
        $this->reject(fn (): mixed => $s->act('private', 'join', $stranger));
        self::assertCount(2, $s->app->views->rooms($s->owner));
    }

    public function testInvitationsAreIdentityBoundExpiringAndRevocable(): void
    {
        $s = new LobbyScenario();
        $room = $s->room('friends', $s->policy('friends'));
        $guest = AccessContext::verified('42', 'guest-device', true);
        $other = AccessContext::verified('43', 'guest-device', true);
        $room = $s->app->rooms->invite($room->id, $room->revision, $s->owner, new RoomInvitation('invite', '42', $s->clock->now() + 10));
        self::assertCount(2, $s->app->views->rooms($guest));
        self::assertCount(1, $s->app->views->rooms($other));
        $s->clock->timestamp += 10;
        self::assertCount(1, $s->app->views->rooms($guest));
        $room = $s->app->rooms->invite($room->id, $room->revision, $s->owner, new RoomInvitation('again', '42', $s->clock->now() + 10));
        $s->app->rooms->revoke($room->id, $room->revision, $s->owner, 'again');
        self::assertCount(1, $s->app->views->rooms($guest));
        $this->reject(fn (): mixed => $s->app->rooms->invite($room->id, $room->revision, $guest, new RoomInvitation('forged', '42', PHP_INT_MAX)));
    }

    public function testSearchUsesOnlySupportedCapabilitiesAndExactUnits(): void
    {
        $s = new LobbyScenario();
        $s->add('table');
        $s->add('slot', 'slot', 'classic');
        $s->open();
        $spectator = AccessContext::spectator();
        self::assertCount(2, $s->app->views->search($spectator, new ItemFilter(available: true)));
        self::assertCount(1, $s->app->views->search($spectator, new ItemFilter(freeSeats: 2)));
        self::assertCount(1, $s->app->views->search($spectator, new ItemFilter(entryAmount: 600, entryUnit: Unit::WholeChips)));
        self::assertCount(0, $s->app->views->search($spectator, new ItemFilter(entryAmount: 600, entryUnit: Unit::HalfChips)));
        self::assertCount(1, $s->app->views->search($spectator, new ItemFilter(engine: 'slot', profile: 'classic')));
        self::assertCount(0, $s->app->commands->actions(new ItemId('slot'), $spectator)->actions);
    }

    public function testRoomAdminDoesNotImpersonateParticipants(): void
    {
        $s = new LobbyScenario();
        $s->add('slot', 'slot', 'classic');
        $s->add('table');
        $s->open();
        $player = AccessContext::verified('42', 'phone', true);
        $s->act('slot', 'spin', $player, ['stake' => 2]);
        $admin = AccessContext::verified('admin', 'laptop', true, ['managedRooms' => ['mixed']]);
        $view = $s->app->views->item(new ItemId('slot'), $admin);
        self::assertNull($view->engine->data['ownParticipation']);
        $this->reject(fn (): mixed => $s->act('slot', 'collect', $admin), 'action_unavailable');
        self::assertSame('42', $s->app->views->item(new ItemId('slot'), $player)->engine->data['ownParticipation']);
        $this->reject(fn (): mixed => $s->app->views->item(new ItemId('slot'), AccessContext::verified('42', 'wrong-controller', true)));
    }
}
