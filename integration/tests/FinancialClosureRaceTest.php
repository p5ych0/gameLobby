<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use RuntimeException;

final class FinancialClosureRaceTest extends RaceTestCase
{
    private const array CLOSE = ['kind' => 'status', 'status' => 'closed'];

    public function testClosureAndNewTopUpCannotBothCommit(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $players = $this->app->players;
        $request = new TransferRequest(new OperationId('credit'), $s->first->player, new Amount(new AssetId('CHIP'), 2), $players->provider->id());
        $results = (new RaceRunner())->run(self::CLOSE, ['kind' => 'top-up', 'request' => $request->toArray()]);
        $this->successes($results, 1);
        self::assertSame(DomainException::class, $results[$results[0]['ok'] ? 1 : 0]['type']);
        self::assertSame($results[0]['ok'], $players->profiles->get($s->first->player)->status === ProfileStatus::Closed);
        self::assertSame($results[1]['ok'], $players->store->hasPendingTransfer($s->first->player));
        self::assertCount((int) $results[1]['ok'], $players->store->scan(RecordKind::Outbox));
        self::assertSame(0, $this->countRows('provider_remote'));
    }

    public function testPendingCreditThenPositiveBalanceRejectClosureEvenWithConcurrentConfirmation(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $players = $this->app->players;
        $request = new TransferRequest(new OperationId('inbound'), $s->first->player, new Amount(new AssetId('CHIP'), 2), $players->provider->id());
        $players->funds->topUp($request, $players->provider);
        $close = fn (): mixed => $players->profiles->changeStatus($s->first->player, ProfileStatus::Closed);
        $this->reject($close, DomainException::class);
        $results = (new RaceRunner())->run(self::CLOSE, ['kind' => 'dispatch', 'id' => 'inbound']);
        $this->successes($results, 1);
        self::assertSame(DomainException::class, $results[0]['type']);
        self::assertSame(2, $s->balance($s->first)->available->units);
        $this->reject($close, DomainException::class);
        self::assertSame(ProfileStatus::Active, $players->profiles->get($s->first->player)->status);
        (new LedgerAudit($players->store))->verify();
    }

    public function testCloseAfterWithdrawalRollsBackAndCanBeRetriedAfterRestart(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 1500);
        $request = $s->withdraw($s->first, 1500, 'last');
        $players = $this->app->players;
        $close = fn (): mixed => $players->profiles->changeStatus($s->first->player, ProfileStatus::Closed);
        $this->reject($close, DomainException::class);
        $task = ['kind' => 'dispatch', 'id' => 'last'];
        $this->successes((new RaceRunner())->run($task, $task), 2);
        self::assertSame(0, $s->balance($s->first)->reservedForWithdrawal->units);
        self::assertSame(0, $s->balance($s->first)->available->units);
        self::assertSame(2, $this->countRows('provider_remote'));
        $this->app->unit->faults->arm('before-commit');
        $this->reject($close, RuntimeException::class);
        $restarted = (new Application((new Connection())->open()))->players;
        self::assertSame(ProfileStatus::Active, $restarted->profiles->get($s->first->player)->status);
        $this->successes((new RaceRunner())->run(self::CLOSE, self::CLOSE), 2);
        self::assertSame(ProfileStatus::Closed, $restarted->profiles->get($s->first->player)->status);
        self::assertSame(TransferStatus::Succeeded, $restarted->worker->dispatch($request->id)->status);
        self::assertCount(3, $players->store->scan(RecordKind::Journal));
        (new LedgerAudit($players->store))->verify();
    }

    public function testRaceToResolveProviderCanPublishOnlyOneOutcome(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 1500);
        $request = $s->withdraw($s->first, 1500, 'pending');
        $pending = new Application((new Connection())->open(), $this->app->clock, providerMode: ProviderMode::Pending);
        self::assertSame(TransferStatus::Pending, $pending->players->worker->dispatch($request->id)->status);
        $task = ['kind' => 'resolve', 'id' => 'pending'];
        $results = (new RaceRunner())->run($task + ['status' => 'succeeded'], $task + ['status' => 'failed']);
        $this->successes($results, 1);
        self::assertSame(DomainException::class, $results[$results[0]['ok'] ? 1 : 0]['type']);
        $later = new Application((new Connection())->open(), new Clock($this->app->clock->now() + 30));
        $receipt = $later->players->worker->dispatch($request->id);
        self::assertSame($results[0]['ok'] ? TransferStatus::Succeeded : TransferStatus::Failed, $receipt->status);
        self::assertSame($results[0]['ok'] ? 0 : 3000, $s->balance($s->first)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForWithdrawal->units);
        (new LedgerAudit($later->players->store))->verify();
    }
}
