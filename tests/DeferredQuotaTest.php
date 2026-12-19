<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\ItemStatus;
use P5ych0\GameLobby\Catalog\RoomView;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;
use P5ych0\GameLobby\Tests\Support\LobbyTestCase;

final class DeferredQuotaTest extends LobbyTestCase
{
    private function playing(LobbyScenario $scenario): RoomView
    {
        $scenario->add('table', fields: ['buyInChips' => 600]);
        $room = $scenario->open();
        $scenario->act('table', 'join', $scenario->owner);
        $scenario->act('table', 'join', AccessContext::verified('42', 'phone', true));
        $scenario->act('table', 'start', $scenario->owner);

        return $room;
    }

    private function higherMinimum(RoomView $room): RoomPolicy
    {
        $data = $room->policy->toArray();
        $data['engines']['cards']['profiles']['holdem']['constraints']['buyInChips']['min'] = 700;

        return RoomPolicy::fromArray($data);
    }

    public function testIncompatibleBusyTableCannotCoverAnEngineMinimum(): void
    {
        $s = new LobbyScenario();
        $s->add('slot', 'slot', 'classic');
        $room = $this->playing($s);
        $before = [$s->store->capture(), $s->records->capture()];
        $this->reject(fn (): RoomView => $s->app->rooms->configure($room->id, $room->revision, $s->owner,
            $this->higherMinimum($room)), 'engine_minimum');
        self::assertSame($before, [$s->store->capture(), $s->records->capture()]);
        $after = $s->act('table', 'finish', $s->owner);
        self::assertSame(ItemStatus::Active, $after->status);
        self::assertTrue($after->accepting);
    }

    public function testCompatiblePendingTermsCanCoverTheMinimumAndApplyAfterPlay(): void
    {
        $s = new LobbyScenario();
        $room = $this->playing($s);
        $item = $s->app->views->item(new ItemId('table'), $s->owner);
        $s->app->items->configure($item->id, $room->revision, $item->revision,
            new ItemSpec('cards', 'holdem', ['buyInChips' => 750]), $s->owner);
        $room = $s->app->views->room($room->id, $s->owner);
        $s->app->rooms->configure($room->id, $room->revision, $s->owner, $this->higherMinimum($room));
        self::assertSame(600, $s->app->views->item($item->id, $s->owner)->spec->fields['buyInChips']);
        $after = $s->act('table', 'finish', $s->owner);
        self::assertSame(750, $after->spec->fields['buyInChips']);
        self::assertTrue($after->accepting);
    }

    public function testReplacementCannotBeRemovedWhileBusyTableAwaitsSuspension(): void
    {
        $s = new LobbyScenario();
        $s->add('replacement', fields: ['buyInChips' => 800]);
        $room = $this->playing($s);
        $room = $s->app->rooms->configure($room->id, $room->revision, $s->owner, $this->higherMinimum($room));
        $replacement = $s->app->views->item(new ItemId('replacement'), $s->owner);
        $this->reject(fn (): mixed => $s->app->items->remove($replacement->id, $room->revision, $replacement->revision,
            $s->owner), 'room_quota');
        self::assertSame(ItemStatus::Suspended, $s->act('table', 'finish', $s->owner)->status);
        self::assertTrue($s->app->views->item($replacement->id, $s->owner)->accepting);
    }
}
