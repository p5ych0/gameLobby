<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;
use P5ych0\GameLobby\Tests\Support\LobbyTestCase;

final class QuotaTest extends LobbyTestCase
{
    public function testMixedQuotasAndOpeningMinimum(): void
    {
        $s = new LobbyScenario();
        $this->reject(fn (): mixed => $s->open(), 'room_quota');
        $s->add('one');
        $s->open();
        $s->add('two');
        $this->reject(fn (): mixed => $s->add('three'), 'engine_quota');
        $s->add('slot', 'slot', 'classic');
        $this->reject(fn (): mixed => $s->add('second-slot', 'slot', 'classic'), 'engine_quota');
        $s->add('wheel', 'roulette', 'european');
        $this->reject(fn (): mixed => $s->add('second-wheel', 'roulette', 'european'), 'room_quota');
        self::assertCount(4, $s->app->views->search($s->owner));
    }

    public function testFailedEngineCreationRollsBackReservationAndPlacement(): void
    {
        $s = new LobbyScenario();
        $before = $s->store->capture();
        $s->cards->failCreate = true;
        $this->reject(fn (): mixed => $s->add('fail'));
        self::assertSame($before, $s->store->capture());
        self::assertSame([], $s->records->capture());
        $s->cards->failCreate = false;
        self::assertSame('instance-fail', $s->add('fail')->engine->id->value);
    }

    public function testAnInstanceCannotOccupyTwoPlacements(): void
    {
        $s = new LobbyScenario();
        $s->add('original');
        $room = $s->app->views->room(new RoomId('mixed'), $s->owner);
        $this->reject(fn (): mixed => $s->app->items->add($room->id, $room->revision, new ItemId('duplicate'),
            new InstanceId('instance-original'), new ItemSpec('cards', 'holdem', []), $s->owner));
        self::assertSame(1, $s->app->views->room($room->id, $s->owner)->itemCount);
        self::assertCount(1, $s->records->capture());
    }

    public function testLastRequiredItemMustBeRemovedFromPausedRoom(): void
    {
        $s = new LobbyScenario();
        $item = $s->add('only');
        $room = $s->open();
        $this->reject(fn (): mixed => $s->app->items->remove($item->id, $room->revision, $item->revision, $s->owner), 'room_quota');
        self::assertTrue($s->app->views->item($item->id, $s->owner)->engine->accepting);
        $room = $s->app->rooms->pause($room->id, $room->revision, $s->owner);
        $s->app->items->remove($item->id, $room->revision, $item->revision, $s->owner);
        self::assertCount(0, $s->app->views->search($s->owner));
    }

    public function testMaximumCannotShrinkBelowExistingInstances(): void
    {
        $s = new LobbyScenario();
        $s->add('one');
        $s->add('two');
        $data = $s->policy('mixed')->toArray();
        $data['quota']['max'] = 1;
        $data['engines']['cards']['quota']['max'] = 1;
        $room = $s->app->views->room(new RoomId('mixed'), $s->owner);
        $policy = RoomPolicy::fromArray($data);
        $this->reject(fn (): mixed => $s->app->rooms->configure($room->id, $room->revision, $s->owner, $policy), 'room_quota');
        self::assertSame($room->toArray(), $s->app->views->room($room->id, $s->owner)->toArray());
    }
}
