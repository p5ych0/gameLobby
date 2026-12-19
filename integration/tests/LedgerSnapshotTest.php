<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use PDO;
use DomainException;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\AuditBarrierStatement;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\Bucket;
use P5ych0\GamePlayer\Funds\JournalEntry;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Funds\LedgerLine;
use P5ych0\GamePlayer\Funds\MoneyBook;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Identity\OperationId;

final class LedgerSnapshotTest extends IntegrationTestCase
{
    public function testItem8ConcurrentCommittedCreditUsesOneSnapshot(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 100);
        $other = new Application((new Connection())->open(), $this->app->clock);
        $calls = 0;
        $barrier = function () use ($other, $s, &$calls): void {
            if (++$calls === 1) {
                (new MoneyBook($other->players->store))->post(new JournalEntry(new OperationId('during-audit'),
                    new AssetId('CHIP'), 'top-up', $other->clock->now(),
                    [new LedgerLine(null, Bucket::Control, -200), new LedgerLine($s->first->player, Bucket::Available, 200)]));
            }
        };
        $pdo = $this->app->unit->connection();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AuditBarrierStatement::class, [$barrier]]);
        (new LedgerAudit($this->app->players->store))->verify();
        self::assertSame(1, $calls);
        self::assertSame(400, $s->balance($s->first)->available->units);
        (new LedgerAudit($this->app->players->store))->verify();
        self::assertSame(2, $calls);
    }
    public function testCallerTransactionIsRejectedWithoutCommitOrRollback(): void
    {
        $this->app->unit->run(function (): void {
            $this->reject(fn (): mixed => (new LedgerAudit($this->app->players->store))->verify(), DomainException::class);
            self::assertTrue($this->app->unit->connection()->inTransaction());
            self::assertSame('read committed', $this->app->unit->connection()->query('SHOW transaction_isolation')->fetchColumn());
        });
        self::assertFalse($this->app->unit->connection()->inTransaction());
    }

    public function testRealDiscrepancyAndFingerprintCorruptionRemainVisible(): void
    {
        $this->scenario->player($this->scenario->first, 'Ada', 100);
        $pdo = $this->app->unit->connection();
        $pdo->exec("UPDATE player_records SET document = jsonb_set(document::jsonb, '{available}', '999')::text WHERE kind = 'account' AND player_id IS NOT NULL");
        $this->reject(fn (): mixed => (new LedgerAudit($this->app->players->store))->verify(), DomainException::class);
        $pdo->exec("UPDATE player_records SET document = jsonb_set(document::jsonb, '{fingerprint}', '\"invalid\"')::text WHERE kind = 'journal'");
        $this->expectExceptionMessage('Journal integrity check failed.');
        (new LedgerAudit($this->app->players->store))->verify();
    }
}
