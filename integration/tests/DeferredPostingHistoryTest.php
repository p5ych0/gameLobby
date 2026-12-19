<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\History\HistoryQuery;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use RuntimeException;

final class DeferredPostingHistoryTest extends IntegrationTestCase
{
    private function later(int $seconds): Application
    {
        return new Application($this->app->unit->connection(), new Clock($this->app->clock->now() + $seconds));
    }

    private function withdrawBeforeSettlement(): string
    {
        $this->table();
        $match = $this->finish();
        $requester = new Scenario($this->later(1));
        $request = $requester->withdraw($requester->first, 100, 'withdraw-before-payout');
        $confirmed = $this->later(2)->players->worker->dispatch($request->id);
        self::assertSame(TransferStatus::Succeeded, $confirmed->status);

        // The table still holds 600 whole chips. Each whole chip has two accounting units.
        $balance = $requester->balance($requester->first);
        self::assertSame(1600, $balance->available->units);
        self::assertSame(1200, $balance->reservedForPlay->units);
        self::assertSame(0, $balance->reservedForWithdrawal->units);

        return $match;
    }

    public function testSettlementPostedAfterTheFirstPageIsVisibleBeyondItsCursorExactlyOnce(): void
    {
        $match = $this->withdrawBeforeSettlement();
        $owner = $this->scenario->first;
        $before = $this->later(2)->players->balances->page($owner, $owner->player, new HistoryQuery(limit: 3));
        self::assertSame(['top-up-succeeded', 'reserve', 'withdrawal-hold'], array_column($before->items, 'type'));
        self::assertNotNull($before->next);

        $worker = $this->later(3);
        $worker->settlements->run($match);
        $next = new HistoryQuery(limit: 3, after: $before->next);
        $page = $worker->players->balances->page($owner, $owner->player, $next);
        self::assertSame(['withdrawal-succeeded', 'settlement'], array_column($page->items, 'type'));
        self::assertSame($match, $page->items[1]['match_id']);
        self::assertSame($worker->clock->now(), $page->items[1]['timestamp']);
        self::assertNull($page->next);

        $retry = $this->later(4);
        $retry->settlements->run($match);
        self::assertSame($page->toArray(), $retry->players->balances->page($owner, $owner->player, $next)->toArray());
    }

    public function testFinalHistoryBalanceMatchesTheAccountWhileGameKeepsItsOwnCompletionTime(): void
    {
        $match = $this->withdrawBeforeSettlement();
        $worker = $this->later(3);
        $worker->settlements->run($match);
        $scenario = new Scenario($worker);
        $owner = $scenario->first;
        $account = $scenario->balance($owner);
        self::assertSame(2790, $account->available->units);
        self::assertSame(0, $account->reservedForPlay->units);
        self::assertSame(0, $account->reservedForWithdrawal->units);
        (new LedgerAudit($worker->players->store))->verify();

        $games = $worker->players->games->page($owner, $owner->player, new HistoryQuery(matchId: $match));
        self::assertCount(1, $games->items);
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $this->app->clock->now()), $games->items[0]['finished_utc']);

        $rows = $worker->players->balances->page($owner, $owner->player)->items;
        self::assertCount(5, $rows);
        $last = $rows[array_key_last($rows)];
        self::assertSame($account->toArray(), $last['balance']);
        self::assertSame('settlement', $last['type']);
        self::assertSame($match, $last['match_id']);
    }

    public function testRollbackAndRetryWithASkewedClockPreserveThePostingCursor(): void
    {
        $match = $this->withdrawBeforeSettlement();
        $owner = $this->scenario->first;
        $history = $this->app->players->balances;
        $first = $history->page($owner, $owner->player, new HistoryQuery(limit: 3));
        self::assertNotNull($first->next);
        $after = new HistoryQuery(limit: 1, after: $first->next);
        $before = $history->page($owner, $owner->player, $after);
        self::assertNull($before->next);
        $worker = $this->later(3);
        $worker->unit->faults->arm('before-commit');
        $this->reject(fn (): array => $worker->settlements->run($match), RuntimeException::class);
        self::assertSame($before->toArray(), $history->page($owner, $owner->player, $after)->toArray());

        // This worker's wall clock reads one second earlier than withdrawal confirmation.
        $this->later(1)->settlements->run($match);
        $second = $history->page($owner, $owner->player, $after);
        self::assertSame($before->items, $second->items);
        self::assertNotNull($second->next);
        $last = $history->page($owner, $owner->player, new HistoryQuery(limit: 1, after: $second->next));
        self::assertNull($last->next);
        self::assertSame(['settlement'], array_column($last->items, 'type'));
        self::assertSame($this->app->clock->now() + 1, $last->items[0]['timestamp']);
        self::assertGreaterThan($second->next->sequence, $last->items[0]['sequence']);
        self::assertSame($this->scenario->balance($owner)->toArray(), $last->items[0]['balance']);
        (new LedgerAudit($worker->players->store))->verify();
    }
}
