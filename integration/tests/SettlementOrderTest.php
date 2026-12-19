<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Storage\RecordKind;

final class SettlementOrderTest extends RaceTestCase
{
    public function testConcurrentReversedReplayAfterSettlementHasNoFinancialEffect(): void
    {
        $this->table();
        $match = $this->finish();
        $this->app->settlements->run($match);
        $store = $this->app->players->store;
        $settled = array_values($store->scan(RecordKind::Settlement))[0]['result'];
        $before = $store->scan(RecordKind::Journal);
        $task = ['kind' => 'settlement-replay', 'result' => $settled];
        $this->successes((new RaceRunner())->run($task + ['reverse' => false], $task + ['reverse' => true]), 2);
        self::assertSame($before, $store->scan(RecordKind::Journal));
        self::assertCount(1, $store->scan(RecordKind::Settlement));
        (new LedgerAudit($store))->verify();
    }
}
