<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use OverflowException;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GamePlayer\Transfer\TransferWorker;
use P5ych0\GamePlayer\Transfer\TransferResult;
use P5ych0\GamePlayer\Transfer\ProviderRegistry;
use P5ych0\GamePlayer\Transfer\TopUpProvider;
use P5ych0\GamePlayer\Transfer\TransferStatus;

final class TopUpCapacityRaceTest extends RaceTestCase
{
    public function testDifferentPlayersCompeteForAssetCapacityAndRestartFinishesOnce(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $s->player($s->second, 'Bob', 0);
        $requests = [];
        foreach ([$s->first, $s->second] as $i => $actor) {
            $requests[] = new TransferRequest(new OperationId('capacity-' . $i), $actor->player,
                new Amount(new AssetId('CHIP'), PHP_INT_MAX - 1), $this->app->players->provider->id());
        }
        $results = (new RaceRunner())->run(...array_map(static fn (TransferRequest $request): array =>
            ['kind' => 'top-up', 'request' => $request->toArray()], $requests));
        $this->successes($results, 1);
        $winner = $results[0]['ok'] ? 0 : 1;
        self::assertSame(OverflowException::class, $results[1 - $winner]['type']);
        self::assertCount(1, $this->app->players->store->scan(RecordKind::Transfer));
        self::assertSame(0, $this->countRows('provider_remote'));
        $task = ['kind' => 'dispatch', 'id' => $requests[$winner]->id->value];
        $this->successes((new RaceRunner())->run($task, $task), 2);
        $restarted = new Application((new Connection())->open());
        self::assertSame(TransferStatus::Succeeded, $restarted->players->worker->dispatch($requests[$winner]->id)->status);
        self::assertSame(PHP_INT_MAX - 1, $s->balance([$s->first, $s->second][$winner])->total()->units);
        self::assertSame(1, $this->countRows('provider_remote'));
        self::assertCount(1, $restarted->players->store->scan(RecordKind::Journal));
        (new LedgerAudit($restarted->players->store))->verify();
    }
    public function testExternalSuccessSurvivesLocalCommitFailureAndRestart(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $players = $this->app->players;
        $request = new TransferRequest(new OperationId('commit-failure'), $s->first->player,
            new Amount(new AssetId('CHIP'), PHP_INT_MAX), $players->provider->id());
        $players->funds->topUp($request, $players->provider);
        $provider = $this->createStub(TopUpProvider::class);
        $provider->method('id')->willReturn($players->provider->id());
        $provider->method('idempotent')->willReturn(true);
        $provider->method('topUp')->willReturnCallback(function (TransferRequest $request) use ($players): TransferResult {
            $result = $players->provider->topUp($request);
            $this->app->unit->faults->arm('before-commit');

            return $result;
        });
        $worker = new TransferWorker($players->store, new ProviderRegistry($provider), $this->app->clock);
        self::assertSame(TransferStatus::Pending, $worker->dispatch($request->id)->status);
        self::assertSame(['provider-confirmation-failed'], array_column($players->store->scan(RecordKind::Reconciliation), 'event'));
        self::assertSame(PHP_INT_MAX, $players->store->read(RecordKind::Capacity, 'CHIP')['pending']);
        self::assertSame([], $players->store->scan(RecordKind::Journal));
        $later = new Clock($this->app->clock->now() + 30);
        $restarted = new Application((new Connection())->open(), $later);
        self::assertSame(TransferStatus::Succeeded, $restarted->players->worker->dispatch($request->id)->status);
        self::assertSame(0, $restarted->players->store->read(RecordKind::Capacity, 'CHIP')['pending']);
        self::assertSame(1, $this->countRows('provider_remote'));
        self::assertSame(PHP_INT_MAX, $s->balance($s->first)->total()->units);
        (new LedgerAudit($restarted->players->store))->verify();
    }
}
