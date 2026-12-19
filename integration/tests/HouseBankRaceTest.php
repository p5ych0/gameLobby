<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\CardGames\Table\HouseAccount;
use P5ych0\CardGames\Table\TableStatus;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Storage\RecordKind;

final class HouseBankRaceTest extends RaceTestCase
{
    public function testTwoTablesCannotStartAgainstTheSameLastFiveHundredHouseChips(): void
    {
        $s = $this->scenario;
        $s->seed();
        $bank = new PlayerContext(new PlayerId(HouseAccount::forOwner($s->first->player->value)), 'treasury');
        $third = new PlayerContext(new PlayerId('1003'), 'third-device');
        $s->player($bank, 'House bank', 500);
        $s->player($third, 'Cora', 1500);
        $players = [$s->second, $third];
        foreach (['left', 'right'] as $id) {
            $s->add($id, profile: 'blackjack', fields: ['hands' => 1, 'bankChips' => 500]);
        }
        $s->open();
        $starts = [$this->readyTable('left', $players[0]), $this->readyTable('right', $players[1])];
        $results = (new RaceRunner())->run($this->command($starts[0], $s->first), $this->command($starts[1], $s->first));
        $this->successes($results, 1);
        $winner = $results[0]['ok'] ? 0 : 1;
        $loser = 1 - $winner;
        self::assertSame(DomainException::class, $results[$loser]['type']);
        $this->assertSingleBankHold($bank, $starts[$winner]->target, $starts[$loser]->target);
        $this->settleTable($starts[$winner]->target, $players[$winner]);
        self::assertSame(1000, $s->balance($bank)->available->units);
        $this->app->commands->execute($s->first, $starts[$loser]);
        $this->settleTable($starts[$loser]->target, $players[$loser]);
        foreach ([$bank, $s->first, ...$players] as $actor) {
            self::assertSame($actor === $bank ? 1000 : 3000, $s->balance($actor)->available->units);
            self::assertSame(0, $s->balance($actor)->reservedForPlay->units);
        }
        self::assertCount(2, $this->app->players->store->scan(RecordKind::Settlement));
        self::assertSame([], $this->app->cards->runtime->jobs->pending());
        (new LedgerAudit($this->app->players->store))->verify();
    }

    private function readyTable(string $id, PlayerContext $participant): CommandEnvelope
    {
        $s = $this->scenario;
        $s->act($id, $participant, 'join', ['seat' => 1]);
        $s->act($id, $participant, 'ready');

        return $s->envelope($id, $s->first, 'start');
    }

    private function assertSingleBankHold(PlayerContext $bank, string $winner, string $loser): void
    {
        $s = $this->scenario;
        $tables = $this->app->cards->runtime->store;
        $active = $tables->find('table-'.$winner);
        self::assertSame(TableStatus::Running, $active->status());
        self::assertSame($bank->player->value, $active->match()->houseReservation->request->playerId);
        self::assertSame(TableStatus::Waiting, $tables->find('table-'.$loser)->status());
        self::assertSame(1, $this->countRows('game_sessions'));
        self::assertCount(1, $this->app->players->store->scan(RecordKind::Game));
        $reserves = $this->app->players->store->scan(RecordKind::Reserve);
        $states = array_column($reserves, 'state');
        sort($states, SORT_STRING);
        self::assertSame(['active', 'active', 'held'], $states);
        self::assertSame(0, $s->balance($bank)->available->units);
        self::assertSame(1000, $s->balance($bank)->reservedForPlay->units);
        self::assertSame(3000, $s->balance($s->first)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForPlay->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    private function settleTable(string $id, PlayerContext $participant): void
    {
        $response = $this->scenario->act($id, $participant, 'act', ['action' => 'sit-out', 'arguments' => []]);
        self::assertSame('settling', $response['engine']['data']['status']);
        $this->app->settlements->run($response['engine']['data']['match_id']);
    }
}
