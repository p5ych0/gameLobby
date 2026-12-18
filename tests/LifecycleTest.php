<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\ItemStatus;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;
use P5ych0\GameLobby\Tests\Support\LobbyTestCase;

final class LifecycleTest extends LobbyTestCase
{
    public function testDrainingRetainsQuotaUntilCurrentParticipationCompletes(): void
    {
        $s = new LobbyScenario();
        $s->add('table');
        $s->add('slot', 'slot', 'classic');
        $room = $s->open();
        $player = AccessContext::verified('42', 'phone', true);
        $item = $s->act('slot', 'spin', $player, ['stake' => 5]);
        $item = $s->app->items->remove($item->id, $room->revision, $item->revision, $s->owner);
        self::assertSame(ItemStatus::Draining, $item->status);
        self::assertFalse($item->accepting);
        $this->reject(fn (): mixed => $s->add('replacement', 'slot', 'classic'), 'engine_quota');
        $item = $s->act('slot', 'collect', $player);
        self::assertSame(ItemStatus::Removed, $item->status);
        self::assertCount(1, $s->app->views->search($player));
        self::assertSame(ItemStatus::Active, $s->add('replacement', 'slot', 'classic')->status);
    }

    public function testAnIncompatiblePolicyPreservesBusyTermsAndSuspendsAfterCompletion(): void
    {
        $s = new LobbyScenario();
        $s->add('table');
        $s->add('slot', 'slot', 'classic');
        $room = $s->open();
        $player = AccessContext::verified('42', 'phone', true);
        $s->act('slot', 'spin', $player, ['stake' => 5]);
        $data = $room->policy->toArray();
        $data['engines']['slot']['common']['constraints']['baseBetChips']['max'] = 2;
        $room = $s->app->rooms->configure($room->id, $room->revision, $s->owner, RoomPolicy::fromArray($data));
        $item = $s->app->views->item(new ItemId('slot'), $player);
        self::assertFalse($item->accepting);
        self::assertSame(5, $item->spec->fields['baseBetChips']['max']);
        $item = $s->act('slot', 'collect', $player);
        self::assertSame(ItemStatus::Suspended, $item->status);
        $this->reject(fn (): mixed => $s->add('another', 'slot', 'classic'), 'engine_quota');
        $item = $s->app->items->configure($item->id, $room->revision, $item->revision,
            new ItemSpec('slot', 'classic', ['baseBetChips' => ['min' => 1, 'max' => 2]]), $s->owner);
        self::assertTrue($item->accepting);
        self::assertSame(2, $item->spec->fields['baseBetChips']['max']);
    }

    public function testExplicitNewTermsApplyOnlyAfterCurrentGame(): void
    {
        $s = new LobbyScenario();
        $s->add('table');
        $s->add('slot', 'slot', 'classic');
        $room = $s->open();
        $item = $s->act('slot', 'spin', $s->owner, ['stake' => 5]);
        $item = $s->app->items->configure($item->id, $room->revision, $item->revision,
            new ItemSpec('slot', 'classic', ['baseBetChips' => ['min' => 1, 'max' => 3]]), $s->owner);
        self::assertSame(5, $item->spec->fields['baseBetChips']['max']);
        self::assertFalse($item->accepting);
        $item = $s->act('slot', 'collect', $s->owner);
        self::assertSame(3, $item->spec->fields['baseBetChips']['max']);
        self::assertTrue($item->accepting);
        self::assertSame(1, $item->engine->data['consentInvalidations']);
        $this->reject(fn (): mixed => $s->act('slot', 'spin', $s->owner, ['stake' => 5]));
    }

    public function testWaitingConfigurationInvalidatesConsentBeforeStarting(): void
    {
        $s = new LobbyScenario();
        $s->add('table');
        $room = $s->open();
        $s->act('table', 'join', $s->owner);
        $item = $s->act('table', 'join', AccessContext::verified('42', 'phone', true));
        self::assertArrayHasKey('start', $s->app->commands->actions($item->id, $s->owner)->actions);
        $item = $s->app->items->configure($item->id, $room->revision, $item->revision,
            new ItemSpec('cards', 'holdem', ['buyInChips' => 750]), $s->owner);
        self::assertSame(0, $item->engine->data['participants']);
        self::assertArrayNotHasKey('start', $s->app->commands->actions($item->id, $s->owner)->actions);
        self::assertSame(750, $item->spec->fields['buyInChips']);
    }

    public function testClosingRoomLetsCurrentGameFinishButPreventsNewAdmissions(): void
    {
        $s = new LobbyScenario();
        $s->add('table');
        $s->add('slot', 'slot', 'classic');
        $room = $s->open();
        $s->act('slot', 'spin', $s->owner, ['stake' => 1]);
        $room = $s->app->rooms->close($room->id, $room->revision, $s->owner);
        $this->reject(fn (): mixed => $s->open());
        $this->reject(fn (): mixed => $s->add('new'));
        self::assertSame(ItemStatus::Draining, $s->app->views->item(new ItemId('slot'), $s->owner)->status);
        self::assertSame(ItemStatus::Removed, $s->act('slot', 'collect', $s->owner)->status);
        self::assertSame(0, $s->app->views->room(new RoomId('mixed'), $s->owner)->itemCount);
    }
}
