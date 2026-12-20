<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\CardGames\Table\FundingCodec;
use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use P5ych0\GameIntegration\Storage\RestoredSettlementAudit;
use P5ych0\GameIntegration\Storage\WorkSchedule;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GameLobby\Identity\RoomId;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredSettlementTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string JOB = 'Missing or unexpected settlement job.';
    private const string PLAN = 'Invalid restored table settlement plan.';
    private const string TARGET = 'Settlement job targets another placement.';
    private const string PLACEMENT = 'Invalid restored card table placement.';
    private const string INVALID = 'Invalid restored settlement schedule.';
    private const string SCHEDULE = 'Missing or unexpected settlement schedule.';
    private const string DIFFERENT = 'Settlement job differs from the table plan.';
    private const string COMPLETE = 'Settlement completion differs from the table.';
    private const string PAID = 'Archived card plan differs from its settlement.';
    private const string START = 'Current card game differs from its table or placement.';

    public static function mutations(): array
    {
        $work = 'UPDATE work_schedule SET ';
        $job = 'UPDATE settlement_jobs SET ';
        $table = "UPDATE game_tables SET document = jsonb_set(document::jsonb, ";

        return [
            'wrong plan' => [$job . "plan = '{}'", self::DIFFERENT],
            'noncanonical plan rejected by worker' => [$job . "plan = plan || ' '", self::DIFFERENT],
            'wrong match key' => [$job . "match_id = 'other'", self::JOB],
            'wrong target item' => [$job . "item_id = 'other'", self::TARGET],
            'wrong target room' => [$job . "room_id = 'other'", self::TARGET],
            ...self::placementMutations(),
            'no table plan' => [$table . "'{settlement}', 'null')::text", self::PLAN],
            'no scores' => [$table . "'{settlement,scores}', 'null')::text", self::PLAN],
            'broken score' => [$table . "'{settlement,scores}', '[{}]')::text", self::PLAN],
            'invalid amounts' => [$table . "'{settlement,entries,0,returned,units}', '-1')::text", self::PLAN],
            'wrong table' => [$table . "'{settlement,match,table_id}', '\"other\"')::text", self::PLAN],
            'wrong session' => [$table . "'{settlement,match,session_id}', '\"other\"')::text", self::PLAN],
            'unexpected deadline' => [$work . 'deadline = 1', self::INVALID],
            'delayed job' => [$work . 'ready_at = work_time() + 60', self::INVALID],
            'invalid lease' => [$work . "lease = 'short'", self::INVALID],
            'long lease' => [$work . "lease = repeat('a', 32), ready_at = work_time() + 60", self::INVALID],
            'long retry' => [$work . 'failures = 1, ready_at = work_time() + 60', self::INVALID],
            'negative retries' => [$work . 'failures = -1', self::INVALID],
        ];
    }

    private static function placementMutations(): array
    {
        $item = "UPDATE catalog_records SET document = jsonb_set(document::jsonb, ";

        return [
            'lost item' => ["DELETE FROM catalog_records WHERE kind = 'item'", self::PLACEMENT],
            'lost placement' => ["DELETE FROM catalog_records WHERE kind = 'placement'", self::PLACEMENT],
            'changed placement key' => ["UPDATE catalog_records SET id = 'other' WHERE kind = 'placement'", self::PLACEMENT],
            'removed item' => [$item . "'{status}', '\"removed\"')::text WHERE kind = 'item'", self::PLACEMENT],
            'different engine' => [$item . "'{terms,spec,engine}', '\"slot\"')::text WHERE kind = 'item'", self::PLACEMENT],
            'different game profile' => [$item . "'{terms,spec,profile}', '\"blackjack\"')::text WHERE kind = 'item'", self::PLACEMENT],
            'invalid accepting flag' => [$item . "'{accepting}', 'null')::text WHERE kind = 'item'", self::PLACEMENT],
            'invalid pending terms' => [$item . "'{pending}', '{}')::text WHERE kind = 'item'", self::PLACEMENT],
            'invalid room policy' => [$item . "'{policy}', '{}')::text WHERE kind = 'room'", self::PLACEMENT],
            'unreadable room policy engine' => [$item . "'{policy,engines,cards}', '{}')::text WHERE kind = 'room'", self::PLACEMENT],
            'unreadable profile' => [$item . "'{policy,engines,cards,common}', '{}')::text WHERE kind = 'room'", self::PLACEMENT],
            'unreadable constraints' => [$item . "'{policy,engines,cards,common,constraints}', '{\"k\":{}}')::text WHERE kind = 'room'", self::PLACEMENT],
            'unreadable invitation' => [$item . "'{invitations}', '[{}]')::text WHERE kind = 'room'", self::PLACEMENT],
            'only item draining' => [$item . "'{status}', '\"draining\"')::text WHERE kind = 'item'", self::PLACEMENT],
            'room closed without drain' => [$item . "'{status}', '\"closed\"')::text WHERE kind = 'room'", self::PLACEMENT],
            'active table suspended' => [$item . "'{status}', '\"suspended\"')::text WHERE kind = 'item'", self::PLACEMENT],
            'wrong owner' => [$item . "'{owner}', '\"other\"')::text WHERE kind = 'room'", self::PLACEMENT],
        ];
    }

    #[DataProvider('mutations')]
    public function testEveryPendingPlanMustStillBeDispatchable(string $sql, string $reason): void
    {
        $this->table();
        $this->finish();
        $audit = new RestoredSettlementAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec($sql));
        $this->rejectRestore($audit->verify(...), $reason);
    }

    public static function afterPayment(): array
    {
        return [
            'orphan schedule' => ["INSERT INTO work_schedule(kind, subject, ready_at) VALUES ('settlement','absent',0)", self::SCHEDULE],
            'completed in queue' => ["INSERT INTO work_schedule(kind, subject, ready_at)
                SELECT 'settlement', match_id, 0 FROM settlement_jobs", self::SCHEDULE],
            'unexpected job' => ["INSERT INTO settlement_jobs(match_id, table_id, room_id, item_id, fingerprint, plan, complete)
                SELECT 'absent', table_id, room_id, item_id, fingerprint, plan, true FROM settlement_jobs", self::JOB],
            'lost receipt' => ['DELETE FROM settlement_jobs', self::JOB],
            'reopened receipt' => ['UPDATE settlement_jobs SET complete = false', self::COMPLETE],
            'changed paid plan' => ["UPDATE settlement_jobs SET plan = '{}'", self::DIFFERENT],
            'missing payment binding' => ["UPDATE player_records SET instance_id = 'other' WHERE kind = 'settlement'", self::PAID],
            'lost table history' => ["UPDATE game_tables SET document = jsonb_set(document::jsonb, '{history}', '[]')::text", self::JOB],
        ];
    }

    #[DataProvider('afterPayment')]
    public function testArchivedResultsRequireMatchingCompletedJobsWithoutWork(string $sql, string $reason): void
    {
        $this->table();
        $this->app->settlements->run($this->finish());
        $audit = new RestoredSettlementAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec($sql));
        $this->rejectRestore($audit->verify(...), $reason);
    }

    public static function inconsistentPayments(): array
    {
        return [['outcome'], ['invalid contribution']];
    }

    #[DataProvider('inconsistentPayments')]
    public function testCompletedJobAndTableCannotTogetherChangeThePaidOutcome(string $mutation): void
    {
        $this->table();
        $match = $this->finish();
        $this->app->settlements->run($match);
        $db = $this->app->unit->connection();
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $job = $this->app->cards->runtime->jobs->get($match);
        $data = json_decode($job['plan'], true, 64, JSON_THROW_ON_ERROR);
        self::assertNotSame('cancelled', $data['outcome']);
        if ($mutation === 'outcome') {
            $data['outcome'] = 'cancelled';
        } else {
            $data['entries'][1]['initial']['units'] += $data['entries'][0]['initial']['units'];
            $data['entries'][0]['initial']['units'] = 0;
        }
        $plan = (new FundingCodec())->plan($data);
        $replace = $db->prepare('UPDATE settlement_jobs SET plan = ?, fingerprint = ?');
        $replace->execute([json_encode($plan->toArray(), JSON_THROW_ON_ERROR), $plan->fingerprint()]);
        self::assertSame(1, $replace->rowCount());
        $table = $this->savedTable();
        $table['history'][0] = $plan->toArray();
        $this->replaceTable($table);
        $this->rejectRestore($audit->verify(...), self::PAID);
    }

    public function testCompletedJobAndTableHistoryCannotDisappearTogetherAfterClosing(): void
    {
        $this->table();
        $match = $this->finish();
        $actor = $this->app->players->access->current($this->scenario->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $actor);
        $this->app->lobby->rooms->close($room->id, $room->revision, $actor);
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $this->app->settlements->run($match);
        $this->acceptRestore($audit->verify(...));
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec("DELETE FROM settlement_jobs WHERE complete"));
        $table = $this->savedTable();
        $table['history'] = [];
        $this->replaceTable($table);
        $this->rejectRestore($audit->verify(...), self::PAID);
    }

    public function testTheWorkerNeedsAllFrozenSeatsBeforeItCanFinishTheGames(): void
    {
        $this->table();
        $this->finish();
        $table = $this->savedTable();
        $audit = new RestoredSettlementAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $table['match']['seats'][0]['number'] = 0;
        $this->replaceTable($table);
        $this->rejectRestore($audit->verify(...), self::START);
        $table['match']['seats'] = [];
        $this->replaceTable($table);
        $this->rejectRestore($audit->verify(...), self::START);
    }

    private function savedTable(): array
    {
        return json_decode($this->app->unit->connection()->query('SELECT document FROM game_tables')->fetchColumn(), true, 64, JSON_THROW_ON_ERROR);
    }

    private function replaceTable(array $table): void
    {
        $statement = $this->app->unit->connection()->prepare('UPDATE game_tables SET document = ?');
        $statement->execute([json_encode($table, JSON_THROW_ON_ERROR)]);
        self::assertSame(1, $statement->rowCount());
    }

    public function testTwoSettlementsOnOneTableAndAnExpiredLeaseRemainIdempotent(): void
    {
        $this->table();
        $first = $this->finish();
        $this->app->settlements->run($first);
        $second = $this->finish();
        self::assertNotSame($first, $second);
        $unit = $this->app->unit;
        $audit = new RestoredSettlementAudit($unit);
        $queue = new WorkSchedule($unit);
        [$work] = $queue->claim('settlement');
        self::assertSame($second, $work['subject']);
        $this->acceptRestore($audit->verify(...));
        $queue->failed($work);
        $this->acceptRestore($audit->verify(...));
        $unit->connection()->exec('UPDATE work_schedule SET ready_at = 0');
        [$leased] = $queue->claim('settlement');
        $unit->connection()->exec('UPDATE work_schedule SET ready_at = 0');
        $this->acceptRestore($audit->verify(...));
        self::assertFalse($queue->start($leased));
        [$fresh] = $queue->claim('settlement');
        self::assertTrue($queue->start($fresh));
        $this->app->settlements->run($fresh['subject']);
        $this->acceptRestore($audit->verify(...));
        $digest = new DatabaseDigest($unit->connection());
        $before = $digest->all();
        $this->app->settlements->run($first);
        $this->app->settlements->run($second);
        self::assertSame($before, $digest->all());
    }

    public function testWorkerAlsoRejectsANoncanonicalPlanBeforePayment(): void
    {
        $this->table();
        $match = $this->finish();
        $db = $this->app->unit->connection();
        $db->exec("UPDATE settlement_jobs SET plan = plan || ' '");
        $digest = new DatabaseDigest($db);
        $before = $digest->all();
        $this->reject(fn (): array => $this->app->settlements->run($match), DomainException::class);
        self::assertSame($before, $digest->all());
    }

    public function testReschedulingAConflictingReceiptCannotReplaceTheOriginal(): void
    {
        $this->table();
        $this->finish();
        $unit = $this->app->unit;
        $unit->connection()->exec("UPDATE settlement_jobs SET fingerprint = 'other'");
        $runtime = $this->app->cards->runtime;
        $table = $runtime->store->find('table-holdem-one');
        $this->reject(fn (): mixed => $unit->run(fn (): mixed => $runtime->jobs->schedule($table)), DomainException::class);
        self::assertSame('other', $unit->connection()->query('SELECT fingerprint FROM settlement_jobs')->fetchColumn());
    }

    public function testBothHistoryCopiesCannotHideAnotherRoomFromTheWorker(): void
    {
        $this->table();
        $match = $this->finish();
        $db = $this->app->unit->connection();
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        foreach (['player_records', 'player_history'] as $table) {
            self::assertSame(1, $db->exec("UPDATE $table SET document =
                replace(document, '\"room_id\":\"mixed\"', '\"room_id\":\"other\"')
                WHERE kind = 'game' AND player_id = '1001'"));
        }
        $digest = new DatabaseDigest($db);
        $before = $digest->all();
        try {
            $this->app->settlements->run($match);
            self::fail('Settlement unexpectedly committed.');
        } catch (DomainException $error) {
            self::assertSame('Game completion does not match its recorded participation or prior result.', $error->getMessage());
        }
        self::assertSame($before, $digest->all());
        $this->rejectRestore($audit->verify(...), 'Current card game differs from its table or placement.');
    }
}
