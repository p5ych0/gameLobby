<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use PDO;
use PDOStatement;
use P5ych0\GameIntegration\Storage\RestoredHistoryAudit;
use P5ych0\GameIntegration\Storage\RestoredParticipationAudit;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\MixedListingCounter;
use P5ych0\GameIntegration\Tests\Support\MixedListingStatement;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\History\GameFinish;
use P5ych0\GamePlayer\History\GameStart;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredParticipationTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string OWNER = 'Game participation has no matching profile or match binding.';
    private const string RESERVE = 'Funded game differs from its reservation.';
    private const string RESULT = 'Funded game differs from its settlement or payout.';
    private const string POSTING = 'Funded game has an invalid journal reference.';

    public static function forgedHistory(): array
    {
        return [
            'missing settlement ID' => ['empty', self::POSTING],
            'unrelated journal ID' => ['extra', self::POSTING],
            'wrong return' => ['returned', self::RESULT],
            'wrong buy-in' => ['buy_in', self::RESERVE],
            'different participation' => ['participation', self::RESERVE],
            'different outcome' => ['outcome', self::RESULT],
            'different completion time' => ['time', self::RESULT],
            'unfinished after settlement' => ['unfinished', self::RESERVE],
        ];
    }

    #[DataProvider('forgedHistory')]
    public function testMatchingSourceAndProjectionStillNeedTheOriginalPayout(string $change, string $error): void
    {
        $this->table();
        $match = $this->finish();
        $audit = new RestoredParticipationAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $this->app->settlements->run($match);
        $this->acceptRestore($audit->verify(...));
        $this->changeGame($change);
        $this->acceptRestore((new RestoredHistoryAudit($this->app->unit))->verify(...));
        $this->rejectRestore($audit->verify(...), $error);
    }

    private function changeGame(string $change): void
    {
        $store = $this->app->players->store;
        $games = $store->scan(RecordKind::Game);
        $id = array_key_first($games);
        $row = $games[$id];
        match ($change) {
            'empty' => $row['finish']['ledger_entries'] = [],
            'extra' => $row['finish']['ledger_entries'][] = 'other',
            'returned' => ++$row['finish']['returned']['units'],
            'buy_in' => ++$row['start']['buy_in']['units'],
            'participation' => $row['start']['participation_id'] = 'other',
            'outcome' => $row['finish']['outcome'] = 'other',
            'time' => ++$row['finish']['finished_at'],
            'unfinished' => $row['finish'] = null,
        };
        $this->app->unit->run(fn (): mixed => $store->replace(RecordKind::Game, $id, $row));
    }

    public static function fundingLinks(): array
    {
        return [
            'missing reserve' => ["DELETE FROM player_records WHERE kind='reserve' AND player_id='1001'", self::RESERVE],
            'wrong original asset' => ["UPDATE player_records SET document=jsonb_set(document::jsonb,
                '{request,amount,asset_id}', '\"CASH\"')::text WHERE kind='reserve' AND player_id='1001'", self::RESERVE],
            'missing settlement' => ["DELETE FROM player_records WHERE kind='settlement'", self::RESULT],
            'wrong payout' => ["UPDATE player_records SET document=jsonb_set(document::jsonb,
                '{result,payouts,0,participation_id}', '\"unrelated\"')::text WHERE kind='settlement'", self::RESULT],
            'different posting' => ["UPDATE player_records SET document=jsonb_set(document::jsonb,
                '{entry,correlations,match_id}', '\"other\"')::text WHERE kind='journal'
                AND document::json #>> '{entry,type}'='settlement'", self::POSTING],
            'wrong owner' => ["UPDATE player_records SET document=jsonb_set(document::jsonb,
                '{changes,1001,player_id}', '\"1002\"')::text WHERE kind='journal'
                AND document::json #>> '{entry,type}'='settlement'", self::POSTING],
        ];
    }

    #[DataProvider('fundingLinks')]
    public function testPaidGameNeedsItsActualFundingRecords(string $mutation, string $error): void
    {
        $this->table();
        $this->app->settlements->run($this->finish());
        $audit = new RestoredParticipationAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec($mutation));
        $this->rejectRestore($audit->verify(...), $error);
    }

    public function testOriginalHoldIsOptionalButAnotherPlayersHoldIsForbidden(): void
    {
        $this->table();
        $this->app->settlements->run($this->finish());
        $store = $this->app->players->store;
        $games = $store->scan(RecordKind::Game);
        $key = array_key_first($games);
        $game = $games[$key];
        $holds = [];
        foreach ($store->scan(RecordKind::Reserve) as $reserve) {
            $holds[$reserve['request']['player_id']] = $reserve['ledger_entries'][0];
        }
        self::assertCount(2, $holds);
        $owner = $game['start']['player_id'];
        array_unshift($game['finish']['ledger_entries'], $holds[$owner]);
        $this->app->unit->run(fn (): mixed => $store->replace(RecordKind::Game, $key, $game));
        $audit = new RestoredParticipationAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        unset($holds[$owner]);
        $game['finish']['ledger_entries'][0] = reset($holds);
        $this->app->unit->run(fn (): mixed => $store->replace(RecordKind::Game, $key, $game));
        $this->acceptRestore((new RestoredHistoryAudit($this->app->unit))->verify(...));
        $this->rejectRestore($audit->verify(...), self::POSTING);
    }

    public static function brokenLinks(): array
    {
        return [
            'missing owner' => ["DELETE FROM player_records WHERE kind='profile' AND id='1001'", self::OWNER],
            'closed during play' => ["UPDATE player_records SET document=replace(document,'active','closed') WHERE kind='profile' AND id='1001'", self::OWNER],
            'missing binding' => ["DELETE FROM player_records WHERE kind='unique' AND document::json->>'scope'='match-instance'", self::OWNER],
            'wrong instance' => ["UPDATE player_records SET document=jsonb_set(document::jsonb,'{fingerprint}','\"other\"')::text
                WHERE kind='unique' AND document::json->>'scope'='match-instance'", self::OWNER],
            'malformed binding' => ["UPDATE player_records SET document='{' WHERE kind='unique'",
                'Missing or malformed participation document.'],
            'deep binding' => ["UPDATE player_records SET document='{\"deep\":' || repeat('[',70) || repeat(']',70) || '}'
                WHERE kind='unique'", 'Invalid participation document.'],
        ];
    }

    #[DataProvider('brokenLinks')]
    public function testScoreOnlyGamesRetainTheirOwnerAndInstance(string $mutation, string $error): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $this->app->players->games->start($this->scoreStart('match'));
        $audit = new RestoredParticipationAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec($mutation));
        $this->rejectRestore($audit->verify(...), $error);
    }

    public function testBlockedParticipantMayFinishAndThenCloseAScoreOnlyProfile(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $players = $this->app->players;
        $start = $this->scoreStart('0');
        $players->games->start($start);
        $players->profiles->changeStatus($s->first->player, ProfileStatus::Blocked);
        $audit = new RestoredParticipationAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $players->games->finish($start, new GameFinish(100, 'draw'));
        $players->profiles->changeStatus($s->first->player, ProfileStatus::Closed);
        $this->acceptRestore($audit->verify(...));
    }

    public function testBatchBoundaryDoesNotIssuePerParticipationQueries(): void
    {
        $this->scenario->player($this->scenario->first, 'Ada', 0);
        for ($i = 0; $i < 257; ++$i) {
            $this->app->players->games->start($this->scoreStart((string) $i));
        }
        $db = $this->app->unit->connection();
        $counter = new MixedListingCounter();
        $audit = new RestoredParticipationAudit($this->app->unit);
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MixedListingStatement::class, [$counter]]);
        try {
            $audit->verify();
        } finally {
            $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertLessThan(15, $counter->queries);
        self::assertSame(257, $db->exec("DELETE FROM player_records WHERE kind='unique'"));
        $this->rejectRestore($audit->verify(...), self::OWNER);
    }

    private function scoreStart(string $match): GameStart
    {
        return new GameStart(new EngineReference('score', 'one'), $match, 'score-only',
            $this->scenario->first->player, new ParticipationId('0'), 100);
    }
}
