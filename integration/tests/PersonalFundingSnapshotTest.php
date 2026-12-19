<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use PDO;
use PDOStatement;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\PlayerReadBarrierStatement;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GamePlayer\Funds\AccountKey;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\Bucket;
use P5ych0\GamePlayer\Funds\JournalEntry;
use P5ych0\GamePlayer\Funds\LedgerLine;
use P5ych0\GamePlayer\Funds\MoneyBook;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Storage\RecordKind;

final class PersonalFundingSnapshotTest extends IntegrationTestCase
{
    public function testConcurrentCreditCannotSeparateActionsFromTheirFundingRequirement(): void
    {
        $this->table(500);
        $s = $this->scenario;
        $other = new Application((new Connection())->open(), $this->app->clock);
        $calls = 0;
        $barrier = function () use ($other, $s, &$calls): void {
            if (++$calls === 1) {
                (new MoneyBook($other->players->store))->post(new JournalEntry(new OperationId('during-funding-read'),
                    new AssetId('CHIP'), 'top-up', $other->clock->now(),
                    [new LedgerLine(null, Bucket::Control, -200), new LedgerLine($s->second->player, Bucket::Available, 200)]));
            }
        };
        $key = (new AccountKey($s->second->player, new AssetId('CHIP')))->value;
        $pdo = $this->app->unit->connection();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PlayerReadBarrierStatement::class, [RecordKind::Account, $key, $barrier]]);
        try {
            $actor = $this->app->players->access->current($s->second);
            $view = $this->app->lobby->views->item(new ItemId('holdem-one'), $actor)->engine;
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertNotContains('join', $view->data['actions']);
        self::assertArrayHasKey('funding_requirement', $view->data);
        self::assertSame(1000, $view->data['funding_requirement']['available']);
        self::assertSame(200, $view->data['funding_requirement']['deficit']);
        self::assertSame(1, $calls);
        $next = $this->app->lobby->views->item(new ItemId('holdem-one'), $actor)->engine;
        self::assertContains('join', $next->data['actions']);
        self::assertArrayNotHasKey('funding_requirement', $next->data);
    }
}
