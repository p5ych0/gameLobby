<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;

final class BalanceRaceTest extends RaceTestCase
{
    public function testTwoTablesCannotBothReserveSixHundredFromNineHundred(): void
    {
        $s = $this->scenario;
        $s->seed(900);
        $s->add('one');
        $s->add('two');
        $s->open();
        $left = $s->envelope('one', $s->first, 'join', ['seat' => 2], 'reserve-one');
        $right = $s->envelope('two', $s->first, 'join', ['seat' => 2], 'reserve-two');
        $this->successes((new RaceRunner())->run($this->command($left, $s->first), $this->command($right, $s->first)), 1);
        $balance = $s->balance($s->first);
        self::assertSame([600, 1200, 0], [$balance->available->units, $balance->reservedForPlay->units, $balance->reservedForWithdrawal->units]);
        self::assertSame(1, $this->countRows('table_seats'));
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testWithdrawalAndTableBuyInCannotOverspendTheSameAvailableBalance(): void
    {
        $this->table(900);
        $s = $this->scenario;
        $buyIn = $s->envelope('holdem-one', $s->first, 'join', ['seat' => 2], 'reserve-race');
        $withdraw = ['kind' => 'withdraw', 'chips' => 500, 'id' => 'withdraw-race'];
        $this->successes((new RaceRunner())->run($this->command($buyIn, $s->first), $withdraw), 1);
        $balance = $s->balance($s->first);
        self::assertContains([$balance->available->units, $balance->reservedForPlay->units, $balance->reservedForWithdrawal->units],
            [[600, 1200, 0], [800, 0, 1000]]);
        self::assertSame(1800, $balance->total()->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }
}
