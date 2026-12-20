<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use PDO;
use PDOStatement;
use P5ych0\GameIntegration\Storage\RestoredCardHistoryAudit;
use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\MixedListingCounter;
use P5ych0\GameIntegration\Tests\Support\MixedListingStatement;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredHistoricalSessionLinkTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string CONFLICT = 'Retained card session differs from the archived plan.';

    public static function cases(): array
    {
        return [
            'permitted removal' => ['DELETE FROM game_sessions', false],
            'other session' => ["UPDATE game_sessions SET id = 'another-session'", true],
            'other table' => ["UPDATE game_sessions SET table_id = 'table-spare'", true],
            'other match' => ["UPDATE game_sessions SET match_id = 'match-00000000000000000000000000000000'", true],
        ];
    }

    #[DataProvider('cases')]
    public function testRetainedSessionMustAgreeWithArchive(string $change, bool $invalid): void
    {
        $this->archive();
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec($change));
        if ($invalid) {
            $this->conflict();

            return;
        }
        self::assertSame(0, $db->query('SELECT count(*) FROM game_sessions')->fetchColumn());
        $this->acceptRestore((new RestoredDatabaseAudit($this->app->unit))->verify(...));
    }

    public static function splitTargets(): array
    {
        return [['table-holdem-one'], ['table-spare']];
    }

    #[DataProvider('splitTargets')]
    public function testBothKeysMustIdentifyTheSameRetainedRow(string $table): void
    {
        $context = $this->archive();
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec("UPDATE game_sessions SET match_id = 'another-match'"));
        $insert = $db->prepare("INSERT INTO game_sessions (id, table_id, match_id, revision, checkpoint)
            SELECT 'another-session', ?, ?, revision, checkpoint FROM game_sessions WHERE id = ?");
        $insert->execute([$table, $context['match_id'], $context['session_id']]);
        self::assertSame(1, $insert->rowCount());
        $links = $db->prepare('SELECT count(*) FROM game_sessions WHERE id = ? OR match_id = ?');
        $links->execute([$context['session_id'], $context['match_id']]);
        self::assertSame(2, $links->fetchColumn());
        $this->conflict();
    }

    public function testTwoArchivesAndACurrentMatchOnOneTableAreIndependent(): void
    {
        $first = $this->archive();
        $this->assertSingleBatch();
        $next = $this->finish();
        self::assertTrue($this->app->settlements->run($next)['complete']);
        $current = $this->scenario->start()['engine']['data'];
        self::assertCount(3, array_unique([$first['match_id'], $next, $current['match_id']]));
        $db = $this->app->unit->connection();
        self::assertSame(3, $db->query('SELECT count(*) FROM game_sessions')->fetchColumn());
        $verify = (new RestoredDatabaseAudit($this->app->unit))->verify(...);
        $this->acceptRestore($verify);
        $this->assertSingleBatch();
        $remove = $db->prepare('DELETE FROM game_sessions WHERE id = ?');
        $remove->execute([$first['session_id']]);
        self::assertSame(1, $remove->rowCount());
        $this->acceptRestore($verify);
        $change = $db->prepare("UPDATE game_sessions SET match_id = 'different' WHERE match_id = ?");
        $change->execute([$next]);
        self::assertSame(1, $change->rowCount());
        $this->conflict();
        self::assertSame($current['session_id'], $db->query("SELECT session_id FROM game_tables WHERE id='table-holdem-one'")->fetchColumn());
    }

    public function testCardCheckLeavesAnOuterTransactionInControl(): void
    {
        $this->archive();
        $unit = $this->app->unit;
        $db = $unit->connection();
        $digest = new DatabaseDigest($db);
        $before = $digest->all();
        $sequence = $this->allocatorState($db);
        $db->beginTransaction();
        try {
            self::assertSame(1, $db->exec("UPDATE game_sessions SET table_id = 'table-spare'"));
            foreach ([new RestoredCardHistoryAudit($unit), new RestoredDatabaseAudit($unit)] as $audit) {
                try {
                    $audit->verify();
                    self::fail('A restore check joined a caller-owned transaction.');
                } catch (DomainException $error) {
                    self::assertSame('A read snapshot requires a separate transaction.', $error->getMessage());
                }
                self::assertTrue($db->inTransaction());
                self::assertFalse($unit->active());
                self::assertSame('table-spare', $db->query('SELECT table_id FROM game_sessions')->fetchColumn());
            }
        } finally {
            $db->rollBack();
        }
        self::assertSame($before, $digest->all());
        self::assertSame($sequence, $this->allocatorState($db));
        $this->acceptRestore((new RestoredDatabaseAudit($unit))->verify(...));
    }

    public function testMalformedJobPlanDoesNotTriggerADatabaseCastError(): void
    {
        $this->archive();
        $unit = $this->app->unit;
        self::assertSame(1, $unit->connection()->exec("UPDATE settlement_jobs SET plan = '{' WHERE complete"));
        $this->rejectRestore((new RestoredDatabaseAudit($unit))->verify(...), 'Settlement job differs from the table plan.');
        $this->rejectRestore((new RestoredCardHistoryAudit($unit))->verify(...), 'Card game scores differ from the archived plan.');
    }

    private function archive(): array
    {
        $this->table();
        $this->scenario->add('spare');
        $match = $this->finish();
        self::assertTrue($this->app->settlements->run($match)['complete']);
        $unit = $this->app->unit;
        $db = $unit->connection();
        $job = $this->app->cards->runtime->jobs->get($match);
        $plan = json_decode($job['plan'], true, 64, JSON_THROW_ON_ERROR);
        $history = $db->query("SELECT document::json->'history' FROM game_tables WHERE id = 'table-holdem-one'")->fetchColumn();
        self::assertTrue($job['complete']);
        self::assertTrue([$plan] === json_decode($history, true, 64, JSON_THROW_ON_ERROR));
        self::assertSame(['table-holdem-one', 'table-spare'], $db->query('SELECT id FROM game_tables ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        self::assertSame(0, $db->query('SELECT count(*) FROM game_tables WHERE session_id IS NOT NULL OR match_id IS NOT NULL')->fetchColumn());
        $context = $plan['match'];
        self::assertSame($match, $context['match_id']);
        self::assertSame('table-holdem-one', $context['table_id']);
        self::assertSame([[$context['session_id'], $context['table_id'], $match]],
            $db->query('SELECT id, table_id, match_id FROM game_sessions')->fetchAll(PDO::FETCH_NUM));
        $this->acceptRestore((new RestoredDatabaseAudit($unit))->verify(...));

        return $context;
    }

    private function conflict(): void
    {
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->rejectRestore($audit->stages()['cards']->verify(...), self::CONFLICT);
        $this->rejectRestore($audit->verify(...), self::CONFLICT);
    }

    private function assertSingleBatch(): void
    {
        $counter = new MixedListingCounter();
        $db = $this->app->unit->connection();
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MixedListingStatement::class, [$counter]]);
        try {
            (new RestoredCardHistoryAudit($this->app->unit))->verify();
        } finally {
            $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertSame(3, $counter->queries);
    }
}
