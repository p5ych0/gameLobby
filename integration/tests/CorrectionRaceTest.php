<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Funds\MoneyBook;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\Direction;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GamePlayer\Transfer\TransferResult;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use RuntimeException;

final class CorrectionRaceTest extends RaceTestCase
{
    public function testTwoCorrectionIdsRaceForOneOriginalAcrossIndependentWorkers(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 100);
        $players = $this->app->players;
        $deposit = new TransferRequest(new OperationId('second-credit'), $s->first->player,
            new Amount(new AssetId('CHIP'), 200), $players->provider->id());
        $players->funds->topUp($deposit, $players->provider);
        $original = $players->worker->dispatch($deposit->id)->ledgerEntries[0];
        self::assertSame(400, $s->balance($s->first)->available->units);
        $task = ['kind' => 'compensate', 'original' => $original];
        $results = (new RaceRunner())->run($task + ['id' => 'left'], $task + ['id' => 'right']);
        $this->successes($results, 1);
        $lost = $results[0]['ok'] ? 1 : 0;
        self::assertSame(DomainException::class, $results[$lost]['type']);
        $id = $lost === 1 ? 'left' : 'right';
        $journal = $players->store->scan(RecordKind::Journal);
        self::assertCount(3, $journal);
        self::assertSame($original, $journal[$id]['entry']['correlations']['correction_of']);
        $winner = $task + ['id' => $id];
        $this->successes((new RaceRunner())->run($winner, $winner), 2);
        self::assertSame($journal, $players->store->scan(RecordKind::Journal));
        self::assertSame(200, $s->balance($s->first)->available->units);
        self::assertCount(3, $players->balances->page($s->first, $s->first->player)->items);
        (new LedgerAudit($players->store))->verify();
    }

    public function testRollbackReleasesTheClaimAndRevertsThePrivateHistory(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 100);
        $players = $this->app->players;
        $book = new MoneyBook($players->store);
        $original = new OperationId($players->balances->page($s->first, $s->first->player)->items[0]['entry_id']);
        $this->reject(function () use ($book, $original, $s, $players): void {
            $this->app->unit->run(function () use ($book, $original, $s, $players): void {
                $book->compensate($original, new OperationId('aborted'), $this->app->clock->now());
                self::assertCount(2, $players->balances->page($s->first, $s->first->player)->items);
                throw new RuntimeException('Simulate a failed outer transaction.');
            });
        }, RuntimeException::class);
        self::assertCount(1, $players->balances->page($s->first, $s->first->player)->items);
        self::assertSame(200, $s->balance($s->first)->available->units);
        $book->compensate($original, new OperationId('retry'), $this->app->clock->now());
        self::assertSame(0, $s->balance($s->first)->available->units);
        self::assertCount(2, $players->store->scan(RecordKind::Journal));
        (new LedgerAudit($players->store))->verify();
    }

    public function testLateContradictionAndValidConfirmationCanRaceAndReplay(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $players = $this->app->players;
        $asset = new AssetId('CHIP');
        $first = new TransferRequest(new OperationId('first'), $s->first->player, new Amount($asset, 200), $players->provider->id());
        $second = new TransferRequest(new OperationId('second'), $s->first->player, new Amount($asset, 400), $players->provider->id());
        $players->funds->topUp($first, $players->provider);
        $players->funds->topUp($second, $players->provider);
        $original = $players->finalizer->confirm(new TransferResult($first, Direction::TopUp, TransferStatus::Succeeded, 'ref-1'));
        $common = ['kind' => 'confirm-top-up', 'reference' => 'ref-2'];
        $late = $common + ['request' => $first->toArray(), 'status' => 'failed', 'event' => 'contradiction'];
        $valid = $common + ['request' => $second->toArray(), 'status' => 'succeeded', 'event' => 'normal'];
        foreach ([[$late, $valid], [$valid, $late]] as [$left, $right]) {
            $this->successes((new RaceRunner())->run($left, $right), 2);
            self::assertSame($original->toArray(), $players->funds->topUp($first, $players->provider)->toArray());
            self::assertSame(TransferStatus::Succeeded, $players->funds->topUp($second, $players->provider)->status);
            self::assertCount(1, $players->store->scan(RecordKind::Reconciliation));
            self::assertCount(2, $players->store->scan(RecordKind::Journal));
            self::assertSame(600, $s->balance($s->first)->available->units);
        }
        (new LedgerAudit($players->store))->verify();
    }
}
