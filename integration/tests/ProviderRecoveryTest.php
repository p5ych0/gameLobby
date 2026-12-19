<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProviderRecoveryTest extends IntegrationTestCase
{
    #[DataProvider('unknownOutcomes')]
    public function testRestartReconcilesUnknownProviderOutcomesExactlyOnce(ProviderMode $mode): void
    {
        $this->scenario->seed();
        $broken = new Application((new Connection())->open(), $this->app->clock, providerMode: $mode);
        $s = new Scenario($broken);
        $request = $s->withdraw($s->first, 100, 'unknown-outcome');
        self::assertSame(TransferStatus::Pending, $broken->players->worker->dispatch($request->id)->status);
        $expected = $mode === ProviderMode::Unavailable ? 'provider-unavailable' : 'provider-outcome-unknown';
        self::assertSame([$expected], array_column($broken->players->store->scan(RecordKind::Reconciliation), 'event'));
        self::assertSame(200, $s->balance($s->first)->reservedForWithdrawal->units);
        $recovered = new Application((new Connection())->open(), new Clock(2000000031));
        self::assertSame(TransferStatus::Succeeded, $recovered->players->worker->dispatch($request->id)->status);
        self::assertSame(TransferStatus::Succeeded, $recovered->players->worker->dispatch($request->id)->status);
        self::assertSame(2800, $s->balance($s->first)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForWithdrawal->units);
        self::assertCount(3, $recovered->players->store->scan(RecordKind::Transfer));
        (new LedgerAudit($recovered->players->store))->verify();
    }

    public static function unknownOutcomes(): array
    {
        return [[ProviderMode::Unavailable], [ProviderMode::TimeoutAfterSuccess]];
    }

    public function testLongOutageBacksOffAcrossRestartsAndRecoversOnce(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 1500);
        $request = $s->withdraw($s->first, 100, str_repeat('Ж', 64));
        $now = $this->app->clock->now();
        foreach ([30, 30, 60, 120, 240, 480, 900, 900, 900] as $index => $delay) {
            $failed = new Application((new Connection())->open(), new Clock($now), providerMode: ProviderMode::Unavailable);
            for ($i = 0; $i < 2; ++$i) {
                self::assertSame(TransferStatus::Pending, $failed->players->worker->dispatch($request->id)->status);
            }
            $row = $failed->players->store->read(RecordKind::Outbox, $request->id->value);
            self::assertSame($index + 1, $row['attempts']);
            self::assertSame($now + $delay, $row['due_at']);
            self::assertSame(200, $s->balance($s->first)->reservedForWithdrawal->units);
            $now += $delay;
        }
        self::assertSame(1, $this->countRemote());
        $recovered = new Application((new Connection())->open(), new Clock($now));
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame(TransferStatus::Succeeded, $recovered->players->worker->dispatch($request->id)->status);
        }
        self::assertSame(2, $this->countRemote());
        self::assertSame(0, $s->balance($s->first)->reservedForWithdrawal->units);
        self::assertSame(2800, $s->balance($s->first)->available->units);
        (new LedgerAudit($recovered->players->store))->verify();
    }

    private function countRemote(): int
    {
        return (int) $this->app->unit->connection()->query('SELECT count(*) FROM provider_remote')->fetchColumn();
    }

    public function testExplicitRefusalReleasesTheWithdrawalHold(): void
    {
        $this->scenario->seed();
        $refusing = new Application((new Connection())->open(), $this->app->clock, providerMode: ProviderMode::Refused);
        $s = new Scenario($refusing);
        $request = $s->withdraw($s->first, 100, 'refused-withdrawal');
        self::assertSame(TransferStatus::Failed, $refusing->players->worker->dispatch($request->id)->status);
        self::assertSame(3000, $s->balance($s->first)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForWithdrawal->units);
        (new LedgerAudit($refusing->players->store))->verify();
    }
}
