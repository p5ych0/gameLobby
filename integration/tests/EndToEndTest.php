<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Transfer\VerifiedProviderEvent;

final class EndToEndTest extends IntegrationTestCase
{
    public function testActualGamesAndFundsConserveEveryHalfUnitAcrossReplays(): void
    {
        $this->table();
        $s = $this->scenario;
        $start = $s->start();
        self::assertSame(['p1' => ['player_id' => '1001', 'seat' => 2], 'p2' => ['player_id' => '1002', 'seat' => 5]], $start['engine']['data']['mapping']);
        self::assertSame([1800, 1200], [$s->balance($s->first)->available->units, $s->balance($s->first)->reservedForPlay->units]);
        $fold = $s->envelope('holdem-one', $s->first, 'act', ['action' => 'fold', 'arguments' => []], 'final-fold');
        $terminal = $this->app->commands->execute($s->first, $fold);
        $match = $terminal['engine']['data']['match_id'];
        self::assertSame('settling', $terminal['engine']['data']['status']);
        $restarted = new Application((new Connection())->open(), $this->app->clock);
        $restarted->settlements->run($match);
        self::assertSame([2990, 3010], [$s->balance($s->first)->available->units, $s->balance($s->second)->available->units]);
        $before = (new DatabaseDigest($this->app->unit->connection()))->all();
        self::assertSame($terminal, $restarted->commands->execute($s->first, $fold));
        $restarted->settlements->run($match);
        self::assertSame($before, (new DatabaseDigest($this->app->unit->connection()))->all());
        $request = $s->withdraw($s->first, 100, 'withdraw-100');
        $this->app->players->worker->dispatch($request->id);
        $result = $this->app->players->provider->status($request->id);
        $event = VerifiedProviderEvent::authenticated('demo-provider', 'event-1');
        $this->app->players->finalizer->confirm($result, $event);
        $this->app->players->finalizer->confirm($result, $event);
        self::assertSame([2790, 3010], [$s->balance($s->first)->available->units, $s->balance($s->second)->available->units]);
        self::assertSame(0, $s->balance($s->first)->reservedForPlay->units);
        $history = $this->app->players->games->page($s->first, $s->first->player)->items;
        self::assertCount(1, $history);
        self::assertSame(-10, $history[0]['net_units']);
        (new LedgerAudit($this->app->players->store))->verify();
    }
}
