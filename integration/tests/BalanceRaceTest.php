<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\History\HistoryQuery;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Transfer\TransferRequest;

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

    public function testConcurrentTopUpAndDelayedSettlementFollowTheSameOwnerCursorOnce(): void
    {
        $this->table();
        $match = $this->finish();
        $s = $this->scenario;
        $owner = $s->first;
        $players = $this->app->players;
        $before = $players->balances->page($owner, $owner->player, new HistoryQuery(limit: 1));
        self::assertNotNull($before->next);
        $deposit = new TransferRequest(new OperationId('extra'), $owner->player,
            new Amount(new AssetId('CHIP'), 200), $players->provider->id());
        $players->funds->topUp($deposit, $players->provider);
        $credit = ['kind' => 'confirm-top-up', 'request' => $deposit->toArray(), 'status' => 'succeeded', 'reference' => 'extra'];
        $payout = ['kind' => 'settle', 'matchId' => $match];
        $race = new RaceRunner();
        $this->successes($race->run($payout, $credit), 2);
        $query = new HistoryQuery(after: $before->next);
        $page = $players->balances->page($owner, $owner->player, $query);
        self::assertNull($page->next);
        self::assertSame('reserve', $page->items[0]['type']);
        self::assertEqualsCanonicalizing(['reserve', 'top-up-succeeded', 'settlement'], array_column($page->items, 'type'));
        self::assertSame([$this->app->clock->now()], array_unique(array_column($page->items, 'timestamp')));
        self::assertGreaterThan($page->items[0]['sequence'], $page->items[1]['sequence']);
        self::assertGreaterThan($page->items[1]['sequence'], $page->items[2]['sequence']);
        self::assertSame(3190, $s->balance($owner)->available->units);
        self::assertSame($s->balance($owner)->toArray(), $page->items[2]['balance']);
        $this->successes($race->run($credit, $payout), 2);
        self::assertSame($page->toArray(), $players->balances->page($owner, $owner->player, $query)->toArray());
        (new LedgerAudit($players->store))->verify();
    }
}
