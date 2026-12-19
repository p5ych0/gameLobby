<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use InvalidArgumentException;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\Bucket;
use P5ych0\GamePlayer\Funds\JournalEntry;
use P5ych0\GamePlayer\Funds\LedgerLine;
use P5ych0\GamePlayer\Funds\MoneyBook;
use P5ych0\GamePlayer\History\HistoryQuery;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Transfer\TransferOutbox;

final class PlayerSelectionTest extends IntegrationTestCase
{
    public function testSameTimestampPaginationAndEveryFilterStayOwnerScoped(): void
    {
        $this->table();
        $match = $this->finish();
        $s = $this->scenario;
        $players = $this->app->players;
        $alice = $s->first->player;
        $started = new HistoryQuery(type: 'started', engineId: 'cards', matchId: $match, profile: 'holdem', assetId: 'CHIP');
        $first = $players->games->page($s->first, $alice, $started);
        self::assertCount(1, $first->items);
        $this->app->settlements->run($match);
        self::assertSame([], $players->games->page($s->first, $alice, $started)->items);
        $finished = $players->games->page($s->first, $alice, new HistoryQuery(type: 'completed'));
        self::assertSame($first->items[0]['sequence'], $finished->items[0]['sequence']);
        self::assertSame(-10, $finished->items[0]['net_units']);
        self::assertSame([], $players->games->page($s->first, $alice, new HistoryQuery(profile: 'other'))->items);
        $this->reject(fn (): mixed => $players->balances->page($s->second, $alice), DomainException::class);
        $this->reject(fn (): mixed => $players->games->page($s->second, $alice), DomainException::class);
        $this->reject(fn (): mixed => $players->balances->page($s->first, $alice, $started), InvalidArgumentException::class);
        $time = $this->app->clock->now();
        $begin = $players->balances->page($s->first, $alice, new HistoryQuery($time, $time, limit: 2));
        self::assertNotNull($begin->next);
        self::assertSame(['top-up-succeeded', 'reserve'], array_column($begin->items, 'type'));
        $last = $players->balances->page($s->first, $alice, new HistoryQuery($time, $time, limit: 2, after: $begin->next));
        self::assertNull($last->next);
        self::assertSame(['settlement'], array_column($last->items, 'type'));
        self::assertSame(2990, $last->items[0]['balance']['available']);
        $query = new HistoryQuery(type: 'settlement', matchId: $match, engineId: 'cards', assetId: 'CHIP');
        $other = $players->balances->page($s->second, $s->second->player, $query);
        self::assertSame(3010, $other->items[0]['balance']['available']);
        self::assertSame($last->items[0]['entry_id'], $other->items[0]['entry_id']);
        self::assertSame([], $players->balances->page($s->first, $alice, new HistoryQuery(from: $time + 1))->items);
    }

    public function testFreeFormJournalCorrelationsMatchOnlyExactStrings(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $players = $this->app->players;
        $book = new MoneyBook($players->store);
        $player = $s->first->player;
        $long = str_repeat('x', 4096);
        $values = [[123, '456'], ['123', 456], ['123', '456'], [true, ['456']], ["123\0", "456\0"], ['123%00', '456%00'], [$long, $long]];
        foreach ($values as $index => [$engine, $match]) {
            $book->post(new JournalEntry(new OperationId('probe-'.$index), new AssetId('CHIP'), 'probe', $this->app->clock->now(),
                [new LedgerLine(null, Bucket::Control, -2), new LedgerLine($player, Bucket::Available, 2)],
                ['engine_id' => $engine, 'match_id' => $match]));
        }
        $all = $players->balances->page($s->first, $player)->items;
        self::assertSame(array_column($values, 0), array_column($all, 'engine_id'));
        self::assertSame(array_column($values, 1), array_column($all, 'match_id'));
        $ids = static fn (HistoryQuery $query): array => array_column($players->balances->page($s->first, $player, $query)->items, 'entry_id');
        self::assertSame(['probe-1', 'probe-2'], $ids(new HistoryQuery(engineId: '123')));
        self::assertSame(['probe-0', 'probe-2'], $ids(new HistoryQuery(matchId: '456')));
        self::assertSame(['probe-2'], $ids(new HistoryQuery(engineId: '123', matchId: '456')));
        self::assertSame(['probe-4'], $ids(new HistoryQuery(engineId: "123\0", matchId: "456\0")));
        self::assertSame(['probe-5'], $ids(new HistoryQuery(engineId: '123%00', matchId: '456%00')));
        self::assertSame(['probe-6'], $ids(new HistoryQuery(engineId: $long, matchId: $long)));
        self::assertSame([], $ids(new HistoryQuery(type: "probe\0extra")));
        self::assertSame([], $ids(new HistoryQuery(assetId: "CHIP\0extra")));
    }

    public function testActiveSelectionMatchesEngineMatchStateAndOptionalParticipation(): void
    {
        $this->table();
        $match = $this->finish();
        $store = $this->app->players->store;
        $all = $store->activeReserves('cards', $match, null);
        self::assertCount(2, $all);
        $only = new ParticipationId($all[0]['request']['participation_id']);
        self::assertSame([$all[0]], $store->activeReserves('cards', $match, $only));
        self::assertSame([], $store->activeReserves('other', $match, null));
        self::assertSame([], $store->activeReserves('cards', 'other', null));
        self::assertSame([], $store->activeReserves("cards\0extra", $match, null));
        self::assertSame([], $store->activeReserves('cards', $match."\0extra", null));
        $this->app->settlements->run($match);
        self::assertSame([], $store->activeReserves('cards', $match, null));
    }

    public function testDueIdsUseByteOrderLeaseAndCompletionWithoutLoadingOtherWork(): void
    {
        $s = $this->scenario;
        $s->seed();
        $players = $this->app->players;
        $queue = new TransferOutbox($players->store, $this->app->clock);
        $second = $s->withdraw($s->first, 10, '2');
        $first = $s->withdraw($s->second, 10, '10');
        self::assertSame(['10'], array_column($queue->due(1), 'value'));
        self::assertNotNull($queue->claim($first->id));
        self::assertSame(['2'], array_column($queue->due(), 'value'));
        $players->worker->dispatch($second->id);
        self::assertSame([], $queue->due());
        $retry = new TransferOutbox($players->store, new Clock($this->app->clock->now() + 120));
        self::assertSame(['10'], array_column($retry->due(), 'value'));
    }
}
