<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use RuntimeException;

final class TimeoutSettlementTest extends IntegrationTestCase
{
    private function customGame(): void
    {
        $registries = require __DIR__ . '/Support/timeout-registries.php';
        $this->app = new Application($this->app->unit->connection(), new Clock(2000000000), registries: $registries);
        $this->scenario = new Scenario($this->app);
        $this->table();
        $this->scenario->start();
    }

    private function expiredGame(): TableMaintenance
    {
        $this->customGame();
        $registries = require __DIR__ . '/Support/timeout-registries.php';
        $this->scenario->act('holdem-one', $this->scenario->first, 'disconnect');
        $this->app = new Application($this->app->unit->connection(), new Clock(2000001000), registries: $registries);
        $this->scenario = new Scenario($this->app);

        return new TableMaintenance($this->app->cards->runtime, new CatalogRepository(new PgCatalogStore($this->app->unit)));
    }

    public function testCustomTimeoutAtomicallySchedulesRecoverableSettlement(): void
    {
        $maintenance = $this->expiredGame();
        $maintenance->expire(new ItemId('holdem-one'));
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        self::assertSame('settling', $table->status()->value);
        $match = $table->match()->context->matchId;
        self::assertSame([$match], $this->app->cards->runtime->jobs->pending());
        $digest = new DatabaseDigest($this->app->unit->connection());
        $scheduled = $digest->all();
        $maintenance->expire(new ItemId('holdem-one'));
        self::assertSame($scheduled, $digest->all());
        self::assertSame([$match], $this->app->cards->runtime->jobs->pending());
        $this->app->settlements->run($match);
        self::assertSame([], $this->app->cards->runtime->jobs->pending());
        self::assertSame(2990, $this->scenario->balance($this->scenario->first)->available->units);
        self::assertSame(3010, $this->scenario->balance($this->scenario->second)->available->units);
    }

    public function testCancellationAfterAutomaticDealUsesTheModelBeforeAnyPlayerCommand(): void
    {
        $this->customGame();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'cancel');
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        $match = $table->match()->context->matchId;
        self::assertSame([$match], $this->app->cards->runtime->jobs->pending());
        $this->app->settlements->run($match);
        $this->app->settlements->run($match);
        self::assertSame(2990, $s->balance($s->first)->available->units);
        self::assertSame(3010, $s->balance($s->second)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForPlay->units);
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
        self::assertSame([], $this->app->cards->runtime->jobs->pending());
    }

    public function testOwnerCancellationUsesCustomRulesAndSchedulesFinalSettlement(): void
    {
        $this->customGame();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'act', ['action' => 'call', 'arguments' => []]);
        $s->act('holdem-one', $s->first, 'cancel');
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        self::assertSame('settling', $table->status()->value);
        $match = $table->match()->context->matchId;
        self::assertSame([$match], $this->app->cards->runtime->jobs->pending());
        $this->app->settlements->run($match);
        self::assertSame(3020, $s->balance($s->first)->available->units);
        self::assertSame(2980, $s->balance($s->second)->available->units);
    }

    public function testFailureBeforeCommitRollsBackTimeoutAndItsSettlementJob(): void
    {
        $maintenance = $this->expiredGame();
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->app->unit->faults->arm('before-commit');
        $this->reject(fn (): mixed => $maintenance->expire(new ItemId('holdem-one')), RuntimeException::class);
        self::assertSame($before, $digest->all());
        $maintenance->expire(new ItemId('holdem-one'));
        self::assertCount(1, $this->app->cards->runtime->jobs->pending());
    }
}
