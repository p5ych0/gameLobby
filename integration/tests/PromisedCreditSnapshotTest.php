<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PDOStatement;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\AuditBarrierStatement;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\TransferRequest;

final class PromisedCreditSnapshotTest extends IntegrationTestCase
{
    public static function unclassifiable(): array
    {
        return [
            'unknown status' => [['direction' => 'top-up', 'status' => 'unknown']],
            'unknown direction' => [['direction' => 'unknown', 'status' => 'pending']],
            'missing status' => [['direction' => 'top-up']],
            'missing direction' => [['status' => 'pending']],
        ];
    }

    #[DataProvider('unclassifiable')]
    public function testUnclassifiableTransfersInvalidateTheSnapshot(array $fields): void
    {
        $pdo = $this->app->unit->connection();
        $fields['request'] = ['amount' => ['asset_id' => 'CHIP', 'units' => 19]];
        $insert = $pdo->prepare("INSERT INTO player_records (kind, id, document) VALUES ('transfer', 'unclassified', ?)");
        $insert->execute([json_encode($fields, JSON_THROW_ON_ERROR)]);
        $audit = new LedgerAudit($this->app->players->store);
        $this->reject(fn (): mixed => $audit->verify(), DomainException::class);
        self::assertFalse($pdo->inTransaction());
        self::assertSame([], $this->app->players->store->scan(RecordKind::Capacity));
    }

    public static function invalidDocuments(): array
    {
        return [['[]'], ['null'], ['{'], ['{"status":"pending","direction":"top-up"}']];
    }

    #[DataProvider('invalidDocuments')]
    public function testUnclassifiableDocumentRaisesAnAuditDiscrepancy(string $document): void
    {
        $pdo = $this->app->unit->connection();
        $insert = $pdo->prepare("INSERT INTO player_records (kind, id, document) VALUES ('transfer', 'broken', ?)");
        $insert->execute([$document]);
        $audit = new LedgerAudit($this->app->players->store);
        $this->reject(fn (): mixed => $audit->verify(), DomainException::class);
        self::assertFalse($pdo->inTransaction());
    }

    public function testPendingAmountUsesTheTransferDocumentRegardlessOfFetchModeOrDerivedState(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $players = $this->app->players;
        $amount = new Amount(new AssetId('CHIP'), 19);
        $request = new TransferRequest(new OperationId('pending-credit'), $s->first->player, $amount, $players->provider->id());
        $players->funds->topUp($request, $players->provider);
        $pdo = $this->app->unit->connection();
        self::assertSame(1, $pdo->exec("UPDATE player_records SET state = 'failed' WHERE kind = 'transfer' AND id = 'pending-credit'"));
        $mode = $pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE);
        try {
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_NUM);
            (new LedgerAudit($players->store))->verify();
            self::assertSame([$amount->toArray()], iterator_to_array($players->store->pendingTopUpAmounts()));
        } finally {
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, $mode);
        }
        self::assertFalse($pdo->inTransaction());
    }

    public function testConcurrentDriftAppearsOnTheNextSnapshotWithoutAutomaticRepair(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 100);
        $s->withdraw($s->first, 10, 'pending-debit');
        $players = $this->app->players;
        $request = new TransferRequest(new OperationId('pending-credit'), $s->first->player,
            new Amount(new AssetId('CHIP'), 19), $players->provider->id());
        $players->funds->topUp($request, $players->provider);
        $other = new Application((new Connection())->open(), $this->app->clock);
        $calls = 0;
        $barrier = static function () use ($other, &$calls): void {
            ++$calls;
            $other->unit->run(static function () use ($other): void {
                $other->players->store->replace(RecordKind::Capacity, 'CHIP', ['pending' => 18]);
            });
        };
        $pdo = $this->app->unit->connection();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AuditBarrierStatement::class, [$barrier]]);
        $audit = new LedgerAudit($players->store);
        try {
            $audit->verify();
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertSame(1, $calls);
        $this->reject(fn (): mixed => $audit->verify(), DomainException::class);
        self::assertFalse($pdo->inTransaction());
        self::assertSame(['pending' => 18], $players->store->read(RecordKind::Capacity, 'CHIP'));
        self::assertSame(180, $s->balance($s->first)->available->units);
        self::assertSame(20, $s->balance($s->first)->reservedForWithdrawal->units);
    }
}
