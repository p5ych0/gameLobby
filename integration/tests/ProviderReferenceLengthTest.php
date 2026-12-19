<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\TransferRepository;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProviderReferenceLengthTest extends IntegrationTestCase
{
    public static function validIds(): iterable
    {
        yield 'last ID fitting the original prefix' => [str_repeat('a', 121), 121];
        yield 'one byte over the original prefix budget' => [str_repeat('b', 122), 122];
        yield 'maximum ASCII' => [str_repeat('c', 128), 128];
        yield 'maximum UTF-8' => [str_repeat('Ж', 64), 128];
    }

    #[DataProvider('validIds')]
    public function testTopUpsPreserveTheEntireReferenceAcrossWorkers(string $id, int $bytes): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $before = $this->app->players;
        $after = (new Application((new Connection())->open(), new Clock($this->app->clock->now() + 31)))->players;
        foreach ([$id, substr($id, 0, -2).'XY'] as $value) {
            $op = new OperationId($value);
            $request = new TransferRequest($op, $s->first->player, new Amount(new AssetId('CHIP'), 10), $before->provider->id());
            $before->funds->topUp($request, $before->provider);
            $receipt = $before->worker->dispatch($op);
            self::assertSame(TransferStatus::Succeeded, $receipt->status);
            self::assertSame($receipt->toArray(), $after->funds->topUp($request, $after->provider)->toArray());
            self::assertSame($receipt->toArray(), $after->worker->dispatch($op)->toArray());
            $remote = $after->provider->status($op);
            self::assertSame($value, $remote->providerRef);
            self::assertSame($bytes, strlen($remote->providerRef));
        }
        self::assertSame(20, $s->balance($s->first)->available->units);
        self::assertCount(2, $after->store->scan(RecordKind::Journal));
        (new LedgerAudit($after->store))->verify();
    }

    #[DataProvider('validIds')]
    public function testWithdrawalCompletesOnceForEveryValidIdLength(string $id, int $bytes): void
    {
        self::assertSame($bytes, strlen($id));
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 1500);
        $request = $s->withdraw($s->first, 100, $id);
        self::assertSame(200, $s->balance($s->first)->reservedForWithdrawal->units);
        $receipt = $this->app->players->worker->dispatch($request->id);
        self::assertSame(TransferStatus::Succeeded, $receipt->status);
        self::assertCount(2, $receipt->ledgerEntries);

        $later = new Application((new Connection())->open(), new Clock($this->app->clock->now() + 31));
        $players = $later->players;
        $remote = $players->provider->status($request->id);
        self::assertSame(TransferStatus::Succeeded, $remote->status);
        self::assertSame($id, $remote->request->id->value);
        self::assertNotNull($remote->providerRef);
        self::assertLessThanOrEqual(128, strlen($remote->providerRef));
        self::assertSame($remote->providerRef, (new TransferRepository($players->store))->get($request->id)->providerRef);
        $work = $players->store->read(RecordKind::Outbox, $id);
        self::assertTrue($work['complete']);
        self::assertSame(1, $work['attempts']);

        $digest = new DatabaseDigest($later->unit->connection());
        $before = $digest->all();
        self::assertSame($receipt->toArray(), $players->funds->withdraw($request, $players->provider)->toArray());
        self::assertSame($receipt->toArray(), $players->worker->dispatch($request->id)->toArray());
        self::assertSame($before, $digest->all());
        self::assertSame(2800, $s->balance($s->first)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForWithdrawal->units);
        self::assertCount(3, $players->store->scan(RecordKind::Journal));
        self::assertSame([], $players->store->scan(RecordKind::Reconciliation));
        (new LedgerAudit($players->store))->verify();
    }
}
