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
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Profile\ProfileStatus;

final class BlockedMatchRecoveryTest extends IntegrationTestCase
{
    private function maintain(int $offset): Application
    {
        $app = new Application($this->app->unit->connection(), new Clock($this->app->clock->now() + $offset));
        $maintenance = new TableMaintenance($app->cards->runtime, new CatalogRepository(new PgCatalogStore($app->unit)));
        $maintenance->expire(new ItemId('holdem-one'));

        return $app;
    }

    // Proposed host policy for a temporary block in a game with no automatic timeout action.
    public function testConnectedGuestBlockedOnTurnCanRecoverAfterAControlledPause(): void
    {
        $this->table();
        $s = $this->scenario;
        $match = $s->start()['engine']['data']['match_id'];
        $s->act('holdem-one', $s->first, 'act', ['action' => 'call', 'arguments' => []]);
        $s->app->players->profiles->changeStatus($s->second->player, ProfileStatus::Blocked);
        $this->reject(fn (): array => $s->act('holdem-one', $s->second, 'act',
            ['action' => 'fold', 'arguments' => []], 'blocked-turn'), DomainException::class);

        $this->maintain(1);
        $app = $this->maintain(122);
        $table = $app->cards->runtime->store->find('table-holdem-one');
        self::assertSame('paused', $table->status()->value);
        self::assertSame($match, $table->match()->context->matchId);
        self::assertNotNull($table->seat('1002')->disconnectedUntil);
        self::assertSame([], $app->cards->runtime->jobs->pending());
        foreach ([$s->first, $s->second] as $actor) {
            self::assertSame(1200, $s->balance($actor)->reservedForPlay->units);
        }
        $this->recover(new Scenario($app), $match);
    }

    private function recover(Scenario $s, string $match): void
    {
        $s->app->players->profiles->changeStatus($s->second->player, ProfileStatus::Active);
        $s->act('holdem-one', $s->second, 'reconnect');
        $done = $s->act('holdem-one', $s->second, 'act', ['action' => 'fold', 'arguments' => []]);
        self::assertSame($match, $done['engine']['data']['match_id']);
        self::assertSame('settling', $done['engine']['data']['status']);
        $s->app->settlements->run($match);
        $digest = new DatabaseDigest($s->app->unit->connection());
        $before = $digest->all();
        $s->app->settlements->run($match);
        self::assertSame($before, $digest->all());
        self::assertSame(3020, $s->balance($s->first)->available->units);
        self::assertSame(2980, $s->balance($s->second)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForPlay->units);
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
        (new LedgerAudit($s->app->players->store))->verify();
    }
}
