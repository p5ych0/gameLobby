<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use PHPUnit\Framework\Attributes\DataProvider;

final class WaitingGuestCleanupTest extends IntegrationTestCase
{
    public static function lostAccess(): array
    {
        return ['expiry at deadline' => [false], 'explicit revocation before deadline' => [true]];
    }

    private function roomCommand(CommandKind $kind, array $args): void
    {
        $owner = $this->scenario->first;
        $room = $this->app->lobby->views->room(new RoomId('friends'), $this->app->players->access->current($owner));
        $this->app->commands->execute($owner, new CommandEnvelope(new OperationId('room-'.$room->revision), 'friends',
            $kind, roomRevision: $room->revision, arguments: $args));
    }

    private function waitingTable(): PlayerContext
    {
        $s = $this->scenario;
        $s->seed(0);
        $s->room('friends');
        $s->add('preferans', profile: 'preferans-sochi', fields: ['hands' => 1], roomId: 'friends');
        $third = new PlayerContext(new PlayerId('1003'), 'device-three');
        $s->player($third, 'Claire', 0);
        $this->roomCommand(CommandKind::Invite, ['id' => 'guest', 'playerId' => '1002', 'expiresAt' => 2000000010]);
        $this->roomCommand(CommandKind::Invite, ['id' => 'third', 'playerId' => '1003', 'expiresAt' => 2000001000]);
        $s->open('friends');
        foreach ([$s->first, $s->second, $third] as $index => $actor) {
            $s->act('preferans', $actor, 'join', ['seat' => $index + 1]);
        }
        foreach ([$s->first, $s->second, $third] as $actor) {
            $s->act('preferans', $actor, 'ready');
        }
        $table = $this->app->cards->runtime->store->find('table-preferans');
        self::assertSame('score_only', $table->config()->funding->mode->value);
        self::assertSame(2, $table->seat('1002')?->number);

        return $third;
    }

    #[DataProvider('lostAccess')]
    public function testMaintenanceFreesOnlyTheIneligibleWaitingSeat(bool $revoke): void
    {
        $third = $this->waitingTable();
        if ($revoke) {
            $this->roomCommand(CommandKind::Revoke, ['id' => 'guest']);
        } else {
            $this->app = new Application($this->app->unit->connection(), new Clock(2000000010));
            $this->scenario = new Scenario($this->app);
        }
        $s = $this->scenario;
        $id = new ItemId('preferans');
        $maintenance = new TableMaintenance($this->app->cards->runtime, new CatalogRepository(new PgCatalogStore($this->app->unit)));
        $owner = $this->app->players->access->current($s->first);
        $actor = $this->app->cards->runtime->actors->from($owner);
        self::assertNotContains('start', $this->app->cards->runtime->tables->view('table-preferans', $actor)->actions);
        self::assertNotContains('start', $this->app->lobby->views->item($id, $owner)->engine->data['actions']);
        self::assertArrayNotHasKey('start', $this->app->lobby->commands->actions($id, $owner)->actions);
        $maintenance->expire($id);
        $view = $this->app->lobby->views->item($id, $owner)->engine;
        self::assertSame([1 => '1001', 3 => '1003'], array_column($view->data['seats'], 'player_id', 'number'));
        self::assertSame(1, $view->freeSeats);
        self::assertSame([false, false], array_column($view->data['seats'], 'ready'));
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $maintenance->expire($id);
        self::assertSame($before, $digest->all());

        $replacement = new PlayerContext(new PlayerId('1004'), 'device-four');
        $s->player($replacement, 'Danylo', 0);
        $this->roomCommand(CommandKind::Invite, ['id' => 'replacement', 'playerId' => '1004', 'expiresAt' => 2000001000]);
        $s->act('preferans', $replacement, 'join', ['seat' => 2]);
        foreach ([$s->first, $replacement, $third] as $actor) {
            $s->act('preferans', $actor, 'ready');
        }
        $started = $s->act('preferans', $s->first, 'start');
        self::assertSame('running', $started['engine']['data']['status']);
        $guest = $this->app->players->access->current($s->second);
        $this->reject(fn (): mixed => $this->app->lobby->views->item($id, $guest), DomainException::class);
    }
}
