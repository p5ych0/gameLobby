<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;

final class IndividualBuyInTest extends IntegrationTestCase
{
    public function testThreeDifferentReservationsSurviveRestartAndAllInSettlement(): void
    {
        $third = $this->prepare();
        $actors = [$this->scenario->first, $this->scenario->second, $third];
        $initial = [400, 750, 1000];
        $this->join($actors, $initial);
        $this->scenario->act('individual', $actors[0], 'start');
        $restarted = new Application((new Connection())->open(), $this->app->clock);
        $table = $restarted->cards->runtime->store->find('table-individual');
        self::assertSame(['p1' => 400, 'p2' => 750, 'p3' => 1000], $table->match()->toArray()['session']['setup']['initial_stacks']);
        $this->scenario->act('individual', $actors[0], 'act', ['action' => 'call', 'arguments' => []]);
        foreach ([$actors[1], $actors[2], $actors[0]] as $actor) {
            $command = $this->scenario->envelope('individual', $actor, 'act', ['action' => 'all-in', 'arguments' => []]);
            $result = $restarted->commands->execute($actor, $command);
        }
        self::assertSame('settling', $result['engine']['data']['status']);
        $this->settle($restarted, $result['engine']['data']['match_id'], $actors, $initial);
    }

    public function testAdmissionRejectsOutsideIntervalAndMissingChoiceWithoutMovingFunds(): void
    {
        $this->prepare();
        $s = $this->scenario;
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        foreach ([399, 1001, null] as $amount) {
            $this->reject(fn (): mixed => $s->act('individual', $s->first, 'join', ['seat' => 1, 'buy_in' => $amount]));
            self::assertSame($before, $digest->all());
        }
        $view = $this->app->lobby->views->item(new ItemId('individual'), $this->app->players->access->current($s->first));
        self::assertSame(400, $view->engine->entry->minimum);
        self::assertSame(1000, $view->engine->entry->maximum);
    }

    public function testRoomPolicyRejectsWidenedRangeAndConflictingStackMode(): void
    {
        $s = $this->scenario;
        $s->seed();
        foreach ([['buyInChips' => ['min' => 399, 'max' => 1000], 'stackPolicy' => 'individual_buy_in'],
            ['buyInChips' => ['min' => 400, 'max' => 1001], 'stackPolicy' => 'individual_buy_in'],
            ['buyInChips' => 600, 'stackPolicy' => 'individual_buy_in'],
            ['buyInChips' => ['min' => 400, 'max' => 1000]], ['stackPolicy' => 'continuous_table']] as $fields) {
            $this->reject(fn (): mixed => $s->add('invalid', fields: $fields));
        }
        self::assertSame([], $this->app->unit->connection()->query('SELECT id FROM game_tables')->fetchAll());
    }

    private function prepare(): PlayerContext
    {
        $s = $this->scenario;
        $s->seed();
        $third = new PlayerContext(new PlayerId('1003'), 'third-device');
        $s->player($third, 'Cora', 1500);
        $s->add('individual', fields: ['buyInChips' => ['min' => 400, 'max' => 1000], 'stackPolicy' => 'individual_buy_in', 'hands' => 1]);
        $s->open();

        return $third;
    }

    private function join(array $actors, array $amounts): void
    {
        foreach ($actors as $index => $actor) {
            $this->scenario->act('individual', $actor, 'join', ['seat' => $index + 1, 'buy_in' => $amounts[$index]]);
            self::assertSame(2 * $amounts[$index], $this->scenario->balance($actor)->reservedForPlay->units);
        }
        foreach ($actors as $actor) {
            $this->scenario->act('individual', $actor, 'ready');
        }
    }

    private function settle(Application $app, string $match, array $actors, array $initial): void
    {
        $plan = $app->cards->runtime->store->find('table-individual')->settlement()->toArray();
        self::assertSame(4300, array_sum(array_column(array_column($plan['entries'], 'initial'), 'units')));
        self::assertSame(4300, array_sum(array_column(array_column($plan['entries'], 'returned'), 'units')));
        $app->settlements->run($match);
        $total = 0;
        foreach ($actors as $index => $actor) {
            $balance = $this->scenario->balance($actor);
            $total += $balance->available->units;
            self::assertSame(0, $balance->reservedForPlay->units);
            $history = $app->players->games->page($actor, $actor->player)->items;
            self::assertSame(2 * $initial[$index], $history[0]['buy_in']['units']);
            self::assertSame($balance->available->units - 3000, $history[0]['net_units']);
        }
        self::assertSame(9000, $total);
        $before = (new DatabaseDigest($app->unit->connection()))->all();
        $app->settlements->run($match);
        self::assertSame($before, (new DatabaseDigest($app->unit->connection()))->all());
        (new LedgerAudit($app->players->store))->verify();
    }
}
