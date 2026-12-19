<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;

final class PausedRoomActionsTest extends IntegrationTestCase
{
    public function testPauseHidesAdmissionAndPreparationUntilReopeningButPreservesLeave(): void
    {
        $this->table();
        $s = $this->scenario;
        $third = new PlayerContext(new PlayerId('1003'), 'device-three');
        $s->player($third, 'Claire', 1500);
        $s->act('holdem-one', $s->first, 'join', ['seat' => 2]);
        $s->act('holdem-one', $s->second, 'join', ['seat' => 5]);
        $s->act('holdem-one', $s->first, 'ready');

        $owner = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $paused = $this->app->lobby->rooms->pause($room->id, $room->revision, $owner);
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->reject(fn (): array => $s->act('holdem-one', $third, 'join', ['seat' => 1], 'paused-join'), DomainException::class);
        $this->reject(fn (): array => $s->act('holdem-one', $s->second, 'ready', commandId: 'paused-ready'), DomainException::class);
        $this->reject(fn (): array => $s->act('holdem-one', $s->first, 'unready', commandId: 'paused-unready'), DomainException::class);
        self::assertSame($before, $digest->all());
        $this->checkActions($third, false);

        $this->app->lobby->rooms->open($paused->id, $paused->revision, $owner);
        $this->checkActions($third, true);
        $s->act('holdem-one', $s->second, 'ready');
        $this->checkAction($s->first, 'start', true);
    }

    private function checkActions(PlayerContext $third, bool $open): void
    {
        $s = $this->scenario;
        $this->checkAction($s->first, 'leave', true);
        $this->checkAction($s->second, 'leave', true);
        $this->checkAction($third, 'join', $open);
        $this->checkAction($s->first, 'unready', $open);
        $this->checkAction($s->second, 'ready', $open);
    }

    private function checkAction(PlayerContext $player, string $action, bool $expected): void
    {
        $id = new ItemId('holdem-one');
        $actor = $this->app->players->access->current($player);
        $commands = $this->app->lobby->commands->actions($id, $actor)->actions;
        $view = $this->app->lobby->views->item($id, $actor)->toArray();
        $runtime = $this->app->cards->runtime;
        $table = $runtime->tables->view($view['engine']['id'], $runtime->actors->from($actor));
        self::assertSame($expected, in_array($action, $table->actions, true), 'Table projection for '.$action);
        self::assertSame(array_keys($commands), $view['engine']['data']['actions']);
        self::assertSame($expected, isset($commands[$action]), 'Command list for '.$action);
        self::assertSame($expected, in_array($action, $view['engine']['data']['actions'], true), 'Serialized item for '.$action);
    }
}
