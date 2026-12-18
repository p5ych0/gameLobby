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
