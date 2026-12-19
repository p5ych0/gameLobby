<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Storage\RecordKind;

final class MatchRaceTest extends RaceTestCase
{
    public function testTwoStartsCreateOnlyOneSessionAndOneHistoryPerPlayer(): void
    {
        $this->table();
        $this->ready();
        $s = $this->scenario;
        $left = $s->envelope('holdem-one', $s->first, 'start', commandId: 'start-a');
        $right = $s->envelope('holdem-one', $s->first, 'start', commandId: 'start-b');
        $this->successes((new RaceRunner())->run($this->command($left, $s->first), $this->command($right, $s->first)), 1);
        self::assertSame(1, $this->countRows('game_sessions'));
        self::assertCount(2, $this->app->players->store->scan(RecordKind::Game));
        foreach ($this->app->players->store->scan(RecordKind::Reserve) as $reserve) {
            self::assertSame('active', $reserve['state']);
        }
        self::assertSame(1800, $s->balance($s->first)->available->units);
    }

    public function testTwoSettlementWorkersReturnOneDurableFinalResult(): void
    {
        $this->table();
        $match = $this->finish();
        $task = ['kind' => 'settle', 'matchId' => $match];
        $this->successes((new RaceRunner())->run($task, $task), 2);
        self::assertCount(1, $this->app->players->store->scan(RecordKind::Settlement));
        self::assertSame([], $this->app->cards->runtime->jobs->pending());
        self::assertSame(2990, $this->scenario->balance($this->scenario->first)->available->units);
        self::assertSame(3010, $this->scenario->balance($this->scenario->second)->available->units);
        foreach ($this->app->players->store->scan(RecordKind::Reserve) as $reserve) {
            self::assertSame('settled', $reserve['state']);
        }
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testStartAndExpiryCannotSplitActivationFromTheRoster(): void
    {
        $this->table();
        $this->ready();
        $s = $this->scenario;
        $start = $s->envelope('holdem-one', $s->first, 'start', commandId: 'near-expiry');
        $results = (new RaceRunner())->run($this->command($start, $s->first, 2000000599),
            ['kind' => 'expire', 'itemId' => 'holdem-one', 'time' => 2000000600]);
        self::assertTrue($results[1]['ok']);
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        if ($table->status()->value === 'running') {
            self::assertTrue($results[0]['ok']);
            self::assertCount(2, $table->seats());
            self::assertSame(1200, $s->balance($s->first)->reservedForPlay->units);
        } else {
            self::assertFalse($results[0]['ok']);
            self::assertCount(0, $table->seats());
            self::assertSame(3000, $s->balance($s->first)->available->units);
        }
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testReconnectAndExpiryAtTheSameDeadlineReleaseTheHoldExactlyOnce(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'join', ['seat' => 2]);
        $s->act('holdem-one', $s->first, 'disconnect');
        $reconnect = $s->envelope('holdem-one', $s->first, 'reconnect');
        $results = (new RaceRunner())->run($this->command($reconnect, $s->first, 2000000120),
            ['kind' => 'expire', 'itemId' => 'holdem-one', 'time' => 2000000120]);
        self::assertTrue($results[1]['ok']);
        self::assertContains($results[0]['type'] ?? null, [null, DomainException::class]);
        self::assertSame([], $this->app->cards->runtime->store->find('table-holdem-one')->seats());
        self::assertSame(3000, $s->balance($s->first)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForPlay->units);
        self::assertSame(['released'], array_column($this->app->players->store->scan(RecordKind::Reserve), 'state'));
        self::assertCount(4, $this->app->players->store->scan(RecordKind::Journal));
        (new LedgerAudit($this->app->players->store))->verify();
    }
}
