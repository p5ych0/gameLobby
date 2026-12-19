<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Access\RoomInvitation;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Engine\AuthorizedCommand;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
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

    public function testInactiveOwnerAndDelegateCannotCreateOrManageObjects(): void
    {
        $s = new LobbyScenario();
        $s->add('table');
        $room = $s->open();
        $owner = AccessContext::verified($s->owner->playerId, 'owner', false);
        $delegate = AccessContext::verified('manager', 'phone', false, ['managedRooms' => ['mixed']]);
        $this->reject(fn (): mixed => $s->app->rooms->createLobby(new LobbyId('another'), 'Another', $owner));
        $this->reject(fn (): mixed => $s->app->rooms->create(new RoomId('new'), $room->lobbyId, 'New', $room->policy, $owner));
        foreach ([$owner, $delegate] as $actor) {
            $this->reject(fn (): mixed => $s->app->rooms->pause($room->id, $room->revision, $actor));
        }
        self::assertSame($room->revision, $s->app->views->room($room->id, $s->owner)->revision);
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

    public function testContinuationScopeCannotReadTheRoomOrSwitchSessions(): void
    {
        $s = new LobbyScenario();
        $guest = AccessContext::verified('42', 'phone', true);
        $s->add('table');
        $s->add('slot', 'slot', 'classic');
        $room = $s->open();
        $s->act('slot', 'spin', $guest, ['stake' => 1]);
        $data = $room->policy->toArray();
        $data['visibility'] = 'private';
        $room = $s->app->rooms->configure($room->id, $room->revision, $s->owner, RoomPolicy::fromArray($data));
        self::assertSame([], $s->app->views->search($guest));
        $this->reject(fn (): mixed => $s->app->views->room($room->id, $guest));
        $this->reject(fn (): mixed => $s->app->views->item(new ItemId('table'), $guest));
        $view = $s->app->views->item(new ItemId('slot'), $guest);
        self::assertSame(['collect'], array_keys($s->app->commands->actions($view->id, $guest)->actions));
        $this->reject(fn (): mixed => $s->act('slot', 'collect', $guest));
        $command = new AuthorizedCommand('collect', $view->engine->id, $guest, 'collect',
            $view->engine->revision, sessionId: 'round-'.$view->engine->revision);
        $result = $s->app->commands->execute($view->id, $view->revision, $command);
        self::assertFalse($result->accepting);
        self::assertSame(1, $result->engine->data['rounds']);
        $this->reject(fn (): mixed => $s->app->views->item($view->id, $guest));
    }

    public function testRevocationBlocksContinuationUntilReauthorization(): void
    {
        $s = new LobbyScenario();
        $guest = AccessContext::verified('42', 'phone', true);
        $s->add('table');
        $s->add('slot', 'slot', 'classic');
        $room = $s->open();
        $data = $room->policy->toArray();
        $data['visibility'] = 'private';
        $room = $s->app->rooms->configure($room->id, $room->revision, $s->owner, RoomPolicy::fromArray($data));
        foreach (['first', 'second'] as $id) {
            $room = $s->app->rooms->invite($room->id, $room->revision, $s->owner, new RoomInvitation($id, '42', $s->clock->now() + 10));
        }
        $view = $s->act('slot', 'spin', $guest, ['stake' => 1]);
        $room = $s->app->rooms->revoke($room->id, $room->revision, $s->owner, 'first');
        self::assertTrue($s->app->views->item($view->id, $guest)->engine->busy);
        $room = $s->app->rooms->revoke($room->id, $room->revision, $s->owner, 'second');
        $this->reject(fn (): mixed => $s->app->views->item($view->id, $guest));
        $s->app->rooms->invite($room->id, $room->revision, $s->owner, new RoomInvitation('new', '42', $s->clock->now() + 10));
        self::assertSame(1, $s->act('slot', 'collect', $guest)->engine->data['rounds']);
    }
}
