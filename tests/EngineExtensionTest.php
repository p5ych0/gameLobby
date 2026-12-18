<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Engine\AuthorizedCommand;
use P5ych0\GameLobby\Engine\EngineRegistry;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;
use P5ych0\GameLobby\Tests\Support\LobbyTestCase;

final class EngineExtensionTest extends LobbyTestCase
{
    public function testSlotAndRouletteHaveDistinctSchemasActionsAndRestorableState(): void
    {
        $s = new LobbyScenario();
        $s->add('table');
        $slot = $s->add('slot', 'slot', 'classic');
        $wheel = $s->add('wheel', 'roulette', 'european');
        $s->open();
        self::assertFalse($s->slot->describe()->capabilities->seats);
        self::assertSame(['spin'], array_keys($s->app->commands->actions($slot->id, $s->owner)->actions));
        self::assertSame(['bet'], array_keys($s->app->commands->actions($wheel->id, $s->owner)->actions));
        $this->reject(fn (): mixed => $s->act('wheel', 'bet', $s->owner, ['stake' => 1, 'pocket' => 37]));
        $this->reject(fn (): mixed => $s->act('slot', 'ready', $s->owner), 'action_unavailable');
        $s->act('slot', 'spin', $s->owner, ['stake' => 5]);
        $s->act('wheel', 'bet', $s->owner, ['stake' => 50, 'pocket' => 36]);
        $other = AccessContext::verified('another', 'device', true);
        $this->reject(fn (): mixed => $s->act('slot', 'spin', $other, ['stake' => 1]), 'action_unavailable');
        self::assertTrue($s->roulette->restore($wheel->engine->id)->summary($s->owner)->busy);
        $s->act('wheel', 'resolve', $s->owner);
        self::assertTrue($s->slot->restore($slot->engine->id)->summary($s->owner)->busy);
        self::assertSame(1, $s->roulette->restore($wheel->engine->id)->summary($s->owner)->data['rounds']);
        $s->act('slot', 'collect', $s->owner);
        self::assertSame(1, $s->slot->restore($slot->engine->id)->summary($s->owner)->data['rounds']);
    }

    public function testOldItemAndEngineRevisionsCannotApplyTwice(): void
    {
        $s = new LobbyScenario();
        $s->add('table');
        $s->add('slot', 'slot', 'classic');
        $s->open();
        $view = $s->app->views->item(new ItemId('slot'), $s->owner);
        $command = new AuthorizedCommand('one', $view->engine->id, $s->owner, 'spin', $view->engine->revision, ['stake' => 1]);
        $current = $s->app->commands->execute($view->id, $view->revision, $command);
        $before = [$s->store->capture(), $s->records->capture()];
        $this->reject(fn (): mixed => $s->app->commands->execute($view->id, $view->revision, $command));
        $this->reject(fn (): mixed => $s->app->commands->execute($view->id, $current->revision,
            new AuthorizedCommand('two', $view->engine->id, $s->owner, 'collect', $view->engine->revision)));
        $this->reject(fn (): mixed => $s->app->commands->execute($view->id, $current->revision,
            new AuthorizedCommand('three', new InstanceId('wrong'), $s->owner, 'collect', $current->engine->revision)));
        self::assertSame($before, [$s->store->capture(), $s->records->capture()]);
    }

    public function testRegistryAndCatalogueRejectUnknownOrDuplicateIdentity(): void
    {
        $s = new LobbyScenario();
        self::assertCount(3, $s->registry->descriptors());
        $this->reject(fn (): mixed => new EngineRegistry($s->slot, $s->slot), 'duplicate_engine');
        $this->reject(fn (): mixed => $s->registry->get('untrusted-class'), 'unknown_engine');
        $this->reject(fn (): mixed => $s->app->views->room(new RoomId('absent'), $s->owner));
        $this->reject(fn (): mixed => $s->app->views->item(new ItemId('absent'), $s->owner));
        $s->add('one');
        $this->reject(fn (): mixed => $s->add('one'));
        $s->open();
        $this->reject(fn (): mixed => $s->app->rooms->pause(new RoomId('mixed'), 0, $s->owner));
        self::assertCount(1, $s->app->views->search($s->owner));
    }
}
