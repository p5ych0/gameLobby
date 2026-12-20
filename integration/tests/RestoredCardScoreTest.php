<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Storage\RestoredCardHistoryAudit;
use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use P5ych0\GameIntegration\Storage\RestoredHistoryAudit;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\History\GameFinish;
use P5ych0\GamePlayer\History\GameScore;
use P5ych0\GamePlayer\History\GameStart;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Storage\RecordKind;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredCardScoreTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string DIFFERENT = 'Card game scores differ from the archived plan.';
    private const string SESSION = 'Retained card session differs from the archived plan.';

    public function testExtraScoreHasNoSourceInArchivedPlan(): void
    {
        $this->table();
        $match = $this->finish();
        $this->app->settlements->run($match);
        $this->valid();
        $store = $this->app->players->store;
        $games = $store->scan(RecordKind::Game);
        self::assertCount(2, $games);
        $key = array_key_first($games);
        $game = $games[$key];
        self::assertSame($match, $game['start']['match_id']);
        $job = $this->app->cards->runtime->jobs->get($match);
        self::assertStringNotContainsString('extra-review-score', $job['plan']);
        $game['finish']['scores'][] = (new GameScore('round', 'extra-review-score', 7))->toArray();
        $this->app->unit->run(fn (): mixed => $store->replace(RecordKind::Game, $key, $game));
        self::assertSame($job, $this->app->cards->runtime->jobs->get($match));
        $this->invalid();
    }

    public static function mutations(): array
    {
        return [
            ['missing'], ['duplicate'], ['repeated instead of another'], ['scope'], ['component'],
            ['numerator'], ['denominator'], ['equivalent fraction'], ['another player'],
        ];
    }

    #[DataProvider('mutations')]
    public function testScoresMustBeExactForEveryPlayerEvenWhenTheProjectionAgrees(string $mutation): void
    {
        $this->table();
        $match = $this->finish();
        $this->app->settlements->run($match);
        $this->valid();
        $before = $this->financialState($match);
        [$key, $game, $other] = $this->games();
        $scores = $game['finish']['scores'];
        self::assertSame(['chips', 'committed', 'initial', 'net'], array_column($scores, 'component'));
        self::assertSame('match', $scores[0]['scope']);
        self::assertSame(1, $scores[0]['denominator']);
        self::assertNotSame($other['finish']['scores'][0], $scores[0]);
        match ($mutation) {
            'missing' => array_pop($scores),
            'duplicate' => $scores[] = $scores[0],
            'repeated instead of another' => $scores[1] = $scores[0],
            'scope' => $scores[0]['scope'] = 'round',
            'component' => $scores[0]['component'] = 'Chips',
            'numerator' => ++$scores[0]['numerator'],
            'denominator' => ++$scores[0]['denominator'],
            'equivalent fraction' => $scores[0] = (new GameScore('match', 'chips', $scores[0]['numerator'] * 2, 2))->toArray(),
            'another player' => $scores[0] = $other['finish']['scores'][0],
        };
        $game['finish']['scores'] = $scores;
        $this->replace($key, $game);
        self::assertSame($before, $this->financialState($match));
        $this->invalid();
    }

    public function testComponentOrderDoesNotChangeTheRecordedResult(): void
    {
        $this->table();
        $this->app->settlements->run($this->finish());
        [$key, $game] = $this->games();
        $this->valid();
        $actual = $game['finish']['scores'];
        $game['finish']['scores'] = array_reverse($actual);
        self::assertNotSame($actual, $game['finish']['scores']);
        $this->replace($key, $game);
        $this->valid();
    }

    public function testStandaloneHistoryAndAnotherEngineCanUseIndependentScoring(): void
    {
        $this->table();
        $match = $this->finish();
        $this->app->settlements->run($match);
        $games = $this->app->players->games;
        foreach (['other' => $match, 'cards' => 'independent'] as $engine => $id) {
            $start = new GameStart(new EngineReference($engine, 'table-holdem-one'), $id, 'practice',
                $this->scenario->first->player, new ParticipationId('seat-' . $engine), 100);
            $games->start($start);
            $games->finish($start, new GameFinish(101, 'draw', scores: [new GameScore('round', 'custom', -7, 3)]));
        }
        $this->valid();
    }

    public static function scoreOnlyCases(): array
    {
        return [['lost score'], ['missing game'], ['all missing'], ['cancelled']];
    }

    #[DataProvider('scoreOnlyCases')]
    public function testTrainerScoresAndCancellationWithoutFunding(string $mutation): void
    {
        $cancel = $mutation === 'cancelled';
        $match = $this->trainer($cancel);
        $this->valid();
        $this->app->settlements->run($match);
        $this->valid();
        $job = $this->app->cards->runtime->jobs->get($match);
        $plan = json_decode($job['plan'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('score_only', $plan['mode']);
        self::assertSame([], $plan['entries']);
        self::assertCount($cancel ? 0 : 3, $plan['scores']);
        self::assertSame([], $this->app->players->store->scan(RecordKind::Journal));
        [$key, $game] = $this->games();
        self::assertSame($cancel ? [] : [(new GameScore('hand', 'Cards', 10))->toArray()], $game['finish']['scores']);
        if ($mutation === 'missing game' || $mutation === 'all missing') {
            $filter = $mutation === 'all missing' ? '' : " AND player_id = '1001'";
            foreach (['player_history', 'player_records'] as $table) {
                $affected = $this->app->unit->connection()->exec("DELETE FROM $table WHERE kind = 'game'" . $filter);
                self::assertSame($filter === '' ? 3 : 1, $affected);
            }
        } else {
            $game['finish']['scores'] = $cancel ? [(new GameScore('hand', 'Cards', 10))->toArray()] : [];
            $this->replace($key, $game);
        }
        $this->invalid();
    }

    public function testCancelledTrainerPlanHasNoSeatListFromWhichToRecoverIndividualOwners(): void
    {
        $match = $this->trainer(true);
        $this->app->settlements->run($match);
        $this->valid();
        $games = $this->app->players->store->scan(RecordKind::Game);
        self::assertCount(3, $games);
        $job = $this->app->cards->runtime->jobs->get($match);
        $plan = json_decode($job['plan'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame([], $plan['entries']);
        self::assertSame([], $plan['scores']);
        foreach ($games as $game) {
            self::assertSame([], $game['finish']['scores']);
            self::assertStringNotContainsString(json_encode($game['start']['player_id'], JSON_THROW_ON_ERROR), $job['plan']);
        }
    }

    public static function contextChanges(): array
    {
        return [['lost archive'], ['wrong session'], ['room_id'], ['item_id'], ['lobby_id']];
    }

    #[DataProvider('contextChanges')]
    public function testArchivedTrainerContextMatchesTheGameEvenWithoutAPayout(string $mutation): void
    {
        $this->app->settlements->run($this->trainer(false));
        $this->valid();
        $db = $this->app->unit->connection();
        if ($mutation === 'lost archive') {
            self::assertSame(1, $db->exec("UPDATE game_tables SET document = jsonb_set(document::jsonb, '{history}', '[]')::text"));
            self::assertSame(1, $db->exec('DELETE FROM settlement_jobs'));
        } elseif ($mutation === 'wrong session') {
            self::assertSame(1, $db->exec("UPDATE game_sessions SET id = 'another-session'"));
        } else {
            [$key, $game] = $this->games();
            $game['start'][$mutation] = 'other';
            $this->replace($key, $game);
        }
        $this->invalid($mutation === 'wrong session' ? self::SESSION : self::DIFFERENT);
    }

    public function testHistoricalCheckpointsCanBeRemovedWithoutLosingArchivedScores(): void
    {
        $this->app->settlements->run($this->trainer(false));
        $this->valid();
        self::assertSame(1, $this->app->unit->connection()->exec('DELETE FROM game_sessions'));
        $this->valid();
    }

    public static function sessionConflicts(): array
    {
        return [
            'score only' => [false, "UPDATE game_sessions SET match_id = 'different-match'"],
            'cancelled without points or entries' => [true, "UPDATE game_sessions SET table_id = 'table-spare'"],
        ];
    }

    #[DataProvider('sessionConflicts')]
    public function testArchiveSessionChecksDoNotDependOnMoneyOrScores(bool $cancel, string $sql): void
    {
        $match = $this->trainer($cancel);
        $this->scenario->add('spare');
        self::assertTrue($this->app->settlements->run($match)['complete']);
        $this->valid();
        self::assertSame(1, $this->app->unit->connection()->exec($sql));
        $this->invalid(self::SESSION);
    }

    private function trainer(bool $cancel): string
    {
        $s = $this->scenario;
        $s->seed(0);
        $third = new PlayerContext(new PlayerId('1003'), 'device-three');
        $s->player($third, 'Claire', 0);
        $policy = $this->app->lobby->policies->parse(['id' => 'training', 'visibility' => 'public',
            'minItems' => 1, 'maxItems' => 1, 'engines' => ['cards' => ['minItems' => 1, 'maxItems' => 1,
                'profiles' => ['trainer' => ['players' => [3]]]]]]);
        $actor = $this->app->players->access->current($s->first);
        $this->app->lobby->rooms->create(new RoomId('training'), new LobbyId('demo-lobby'), 'Training', $policy, $actor);
        $s->add('trainer', 'cards', 'trainer', [], 'training');
        $s->open('training');
        $players = [$s->first, $s->second, $third];
        foreach ($players as $index => $player) {
            $s->act('trainer', $player, 'join', ['seat' => $index + 1]);
        }
        foreach ($players as $player) {
            $s->act('trainer', $player, 'ready');
        }
        $start = $s->act('trainer', $s->first, 'start');
        if ($cancel) {
            $s->act('trainer', $s->first, 'cancel');
        } else {
            $s->act('trainer', $s->first, 'act', ['action' => 'finish', 'arguments' => []]);
        }

        return $start['engine']['data']['match_id'];
    }

    private function games(): array
    {
        $games = $this->app->players->store->scan(RecordKind::Game);
        $first = array_key_first($games);

        return [$first, $games[$first], $games[array_key_last($games)]];
    }

    private function financialState(string $match): array
    {
        $records = [$this->app->cards->runtime->jobs->get($match)];
        foreach ([RecordKind::Account, RecordKind::Reserve, RecordKind::Settlement, RecordKind::Journal] as $kind) {
            $records[] = $this->app->players->store->scan($kind);
        }

        return $records;
    }

    private function replace(string $key, array $game): void
    {
        $this->app->unit->run(fn (): mixed => $this->app->players->store->replace(RecordKind::Game, $key, $game));
    }

    private function valid(): void
    {
        $this->acceptRestore((new RestoredDatabaseAudit($this->app->unit))->verify(...));
    }

    private function invalid(string $message = self::DIFFERENT): void
    {
        $this->acceptRestore((new RestoredHistoryAudit($this->app->unit))->verify(...));
        $this->rejectRestore((new RestoredDatabaseAudit($this->app->unit))->verify(...), $message);
        $this->rejectRestore((new RestoredCardHistoryAudit($this->app->unit))->verify(...), $message);
    }
}
