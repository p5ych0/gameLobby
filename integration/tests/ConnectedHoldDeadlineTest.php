<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Storage\RecordKind;
use PHPUnit\Framework\Attributes\DataProvider;

final class ConnectedHoldDeadlineTest extends RaceTestCase
{
    public static function times(): array
    {
        return [[599, true], [600, false], [601, false]];
    }

    #[DataProvider('times')]
    public function testStartMatchesTheFundingDeadlineBeforeMaintenance(int $elapsed, bool $allowed): void
    {
        $this->table();
        $this->ready();
        $app = new Application($this->app->unit->connection(), new Clock(2000000000 + $elapsed));
        $scenario = new Scenario($app);
        $owner = $app->players->access->current($scenario->first);
        $id = new ItemId('holdem-one');
        $view = $app->lobby->views->item($id, $owner);
        $actions = $app->lobby->commands->actions($id, $owner)->actions;
        self::assertSame($allowed, in_array('start', $view->engine->data['actions'], true));
        self::assertSame($allowed, isset($actions['start']));
        if ($allowed) {
            $started = $scenario->act($id->value, $scenario->first, 'start');
            self::assertSame('running', $started['engine']['data']['status']);

            return;
        }
        $digest = new DatabaseDigest($app->unit->connection());
        $before = $digest->all();
        $this->reject(fn (): array => $scenario->act($id->value, $scenario->first, 'start'), DomainException::class);
        self::assertSame($before, $digest->all());
        $this->checkCleanup($app, $scenario, $id);
    }

    #[DataProvider('times')]
    public function testReadyCannotImplicitlyRenewAnExpiredConnectedSeat(int $elapsed, bool $allowed): void
    {
        $this->table();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'join', ['seat' => 2]);
        $app = new Application($this->app->unit->connection(), new Clock(2000000000 + $elapsed));
        $scenario = new Scenario($app);
        $id = new ItemId('holdem-one');
        $actor = $app->players->access->current($scenario->first);
        $actions = $app->lobby->views->item($id, $actor)->engine->data['actions'];
        self::assertSame($allowed, in_array('ready', $actions, true));
        self::assertSame($allowed, isset($app->lobby->commands->actions($id, $actor)->actions['ready']));
        $command = $scenario->envelope($id->value, $scenario->first, 'ready');
        $digest = new DatabaseDigest($app->unit->connection());
        $before = $digest->all();
        if ($allowed) {
            $result = $app->commands->execute($scenario->first, $command);
            self::assertTrue($result['engine']['data']['seats'][0]['ready']);
            self::assertSame($result, $app->commands->execute($scenario->first, $command));
            self::assertCount(1, $app->players->store->scan(RecordKind::Reserve));

            return;
        }
        for ($i = 0; $i < 2; ++$i) {
            $this->reject(fn (): array => $app->commands->execute($scenario->first, $command), DomainException::class);
            self::assertSame($before, $digest->all());
        }
        self::assertCount(1, $app->players->store->scan(RecordKind::Reserve));
        $this->checkCleanup($app, $scenario, $id);
    }

    #[DataProvider('times')]
    public function testDeviceChangeOnAConnectedSeatCannotExtendTheHold(int $elapsed, bool $live): void
    {
        $this->table();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'join', ['seat' => 2]);
        $app = new Application($this->app->unit->connection(), new Clock(2000000000 + $elapsed));
        $scenario = new Scenario($app);
        $replacement = new PlayerContext($scenario->first->player, 'new-device');
        $command = $scenario->envelope('holdem-one', $replacement, 'reconnect');
        $result = $app->commands->execute($replacement, $command);
        self::assertSame($result, $app->commands->execute($replacement, $command));
        self::assertCount($live ? 1 : 0, $result['engine']['data']['seats']);
        $reserve = $app->players->store->scan(RecordKind::Reserve);
        self::assertSame([$live ? 'held' : 'expired'], array_column($reserve, 'state'));
        $seat = $app->cards->runtime->store->find('table-holdem-one')->seat('1001');
        if ($live) {
            self::assertSame('new-device', $seat->controllerId);
            self::assertSame(2000000600, $seat->reservation->request->expiresAt);
        } else {
            self::assertNull($seat);
            $this->checkCleanup($app, $scenario, new ItemId('holdem-one'));
        }
    }

    public function testReadyRacingCleanupAtDeadlineCannotReopenTheHold(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'join', ['seat' => 2]);
        $ready = $s->envelope('holdem-one', $s->first, 'ready');
        $results = (new RaceRunner())->run($this->command($ready, $s->first, 2000000600),
            ['kind' => 'expire', 'itemId' => 'holdem-one', 'time' => 2000000600]);
        $this->successes($results, 1);
        self::assertTrue($results[1]['ok']);
        self::assertSame([], $this->app->cards->runtime->store->find('table-holdem-one')->seats());
        self::assertSame(['expired'], array_column($this->app->players->store->scan(RecordKind::Reserve), 'state'));
        self::assertSame(3000, $s->balance($s->first)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForPlay->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    private function checkCleanup(Application $app, Scenario $scenario, ItemId $id): void
    {
        $maintenance = new TableMaintenance($app->cards->runtime, new CatalogRepository(new PgCatalogStore($app->unit)));
        $maintenance->expire($id);
        self::assertSame([], $app->cards->runtime->store->find('table-holdem-one')->seats());
        foreach ([$scenario->first, $scenario->second] as $player) {
            $balance = $scenario->balance($player);
            self::assertSame(3000, $balance->available->units);
            self::assertSame(0, $balance->reservedForPlay->units);
        }
        $digest = new DatabaseDigest($app->unit->connection());
        $clean = $digest->all();
        $maintenance->expire($id);
        self::assertSame($clean, $digest->all());
        (new LedgerAudit($app->players->store))->verify();
    }
}
