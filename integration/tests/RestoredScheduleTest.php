<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\RestoredTransferAudit;
use P5ych0\GameIntegration\Storage\WorkSchedule;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Transfer\TransferOutbox;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredScheduleTest extends IntegrationTestCase
{
    use RestoreChecks;

    private PDO $db;
    private RestoredTransferAudit $audit;
    private OperationId $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->app->unit->connection();
        $this->audit = new RestoredTransferAudit($this->app->unit);
        $this->id = new OperationId('schedule');
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $players = $this->app->players;
        $request = new TransferRequest($this->id, $s->first->player, new Amount(new AssetId('CHIP'), 19), $players->provider->id());
        $players->funds->topUp($request, $players->provider);
    }

    public function testPendingDeliveryRequiresAnotherDistinctAttemptNumber(): void
    {
        $this->acceptRestore($this->audit->verify(...));
        $this->db->exec("UPDATE player_records SET document = jsonb_set(document::jsonb,
            '{attempts}', '9223372036854775807')::text WHERE kind = 'outbox'");
        $this->rejectRestore($this->audit->verify(...), 'Restored outbox cannot issue another delivery attempt.');
    }

    public static function delays(): array
    {
        return [
            'initial claim' => [true, 0, 30],
            'claim after repeated failures' => [true, 12, 30],
            'first retry' => [false, 1, 2],
            'second retry' => [false, 2, 4],
            'last uncapped retry' => [false, 8, 256],
            'first capped retry' => [false, 9, 300],
            'large retry counter' => [false, 1000000, 300],
        ];
    }

    #[DataProvider('delays')]
    public function testOnlyTheApplicableSchedulerDelayIsAllowed(bool $claim, int $failures, int $delay): void
    {
        $this->db->exec("UPDATE player_records SET document=jsonb_set(document::jsonb, '{due_at}', '0')::text WHERE kind='outbox'");
        $prior = $claim ? $failures : $failures - 1;
        $this->db->prepare("UPDATE work_schedule SET failures = ? WHERE kind = 'transfer'")->execute([$prior]);
        $schedule = new WorkSchedule($this->app->unit);
        $before = $this->db->query('SELECT work_time()')->fetchColumn();
        [$work] = $schedule->claim('transfer');
        self::assertTrue($schedule->start($work));
        if (!$claim) {
            $schedule->failed($work);
        }
        $row = $this->db->query("SELECT failures, lease, ready_at, work_time() FROM work_schedule WHERE kind='transfer'")->fetch(PDO::FETCH_ASSOC);
        self::assertSame($failures, $row['failures']);
        self::assertSame($claim, $row['lease'] !== null);
        self::assertGreaterThanOrEqual($before + $delay, $row['ready_at']);
        self::assertLessThanOrEqual($row['work_time'] + $delay, $row['ready_at']);
        $this->acceptRestore($this->audit->verify(...));

        $this->setDelay($delay + 1);
        $this->acceptRestore($this->audit->verify(...));
        $this->setDelay($delay + 5);
        $this->rejectRestore($this->audit->verify(...), 'Restored transfer schedule exceeds its allowed delay.');
        $this->setDelay(-1);
        $this->acceptRestore($this->audit->verify(...));
        [$next] = $schedule->claim('transfer');
        self::assertSame($work['subject'], $next['subject']);
        self::assertNotSame($work['lease'], $next['lease']);
    }

    private function setDelay(int $seconds): void
    {
        $change = $this->db->prepare("UPDATE work_schedule SET ready_at = work_time() + ? WHERE kind = 'transfer'");
        $change->execute([$seconds]);
        self::assertSame(1, $change->rowCount());
    }

    public function testRetryCounterStartsAtOneAndTheDelaySaturates(): void
    {
        $delays = array_map(WorkSchedule::retryDelay(...), range(1, 10));
        self::assertSame([2, 4, 8, 16, 32, 64, 128, 256, 300, 300], $delays);
        self::assertSame(300, WorkSchedule::retryDelay(PHP_INT_MAX));
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A retry requires a positive failure count.');
        WorkSchedule::retryDelay(0);
    }

    public function testRepeatedFailureAtThePostgreSqlCounterLimitKeepsTheCappedDelay(): void
    {
        $this->db->exec("UPDATE player_records SET document=jsonb_set(document::jsonb, '{due_at}', '0')::text WHERE kind='outbox'");
        $this->db->exec("UPDATE work_schedule SET failures=2147483646 WHERE kind='transfer'");
        $schedule = new WorkSchedule($this->app->unit);
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $this->setDelay(-1);
            $this->acceptRestore($this->audit->verify(...));
            [$work] = $schedule->claim('transfer');
            $before = $this->db->query('SELECT work_time()')->fetchColumn();
            $schedule->failed($work);
            $row = $this->db->query("SELECT failures, lease, ready_at, work_time()
                FROM work_schedule WHERE kind='transfer'")->fetch(PDO::FETCH_ASSOC);
            self::assertSame(2_147_483_647, $row['failures']);
            self::assertNull($row['lease']);
            self::assertGreaterThanOrEqual($before + 300, $row['ready_at']);
            self::assertLessThanOrEqual($row['work_time'] + 300, $row['ready_at']);
            $this->acceptRestore($this->audit->verify(...));
        }
    }

    public function testExpiredDeliveryCanBeReclaimedWithoutStaleHostFailures(): void
    {
        $this->db->exec("UPDATE player_records SET document=jsonb_set(document::jsonb, '{due_at}', '0')::text WHERE kind='outbox'");
        $schedule = new WorkSchedule($this->app->unit);
        [$original] = $schedule->claim('transfer');
        $schedule->failed($original);
        $this->setDelay(-1);
        [$retry] = $schedule->claim('transfer');
        self::assertTrue($schedule->start($retry));

        $now = $this->db->query('SELECT work_time()')->fetchColumn();
        $outbox = new TransferOutbox($this->app->players->store, new Clock($now - 120));
        self::assertNotNull($outbox->claim($this->id));
        $schedule->failed($retry);
        $this->assertOutboxDeadline($now);
        [$reclaimed] = $schedule->claim('transfer');
        self::assertNotSame($retry['lease'], $reclaimed['lease']);
        $this->acceptRestore($this->audit->verify(...));
        $schedule->failed($reclaimed);
        self::assertSame(1, $this->db->query('SELECT failures FROM work_schedule')->fetchColumn());
        $this->acceptRestore($this->audit->verify(...));
    }

    public function testDeliveryLeaseAndLongProviderRetriesKeepTheirOwnFutureDeadlines(): void
    {
        $now = max($this->app->clock->now(), $this->db->query('SELECT work_time()')->fetchColumn());
        foreach ([30, 30, 60, 120, 240, 480, 900, 900] as $delay) {
            $outbox = new TransferOutbox($this->app->players->store, new Clock($now));
            $lease = $outbox->claim($this->id);
            self::assertNotNull($lease);
            $this->assertOutboxDeadline($now + 120);
            $outbox->release($lease, 'provider-unavailable');
            $now += $delay;
            $this->assertOutboxDeadline($now);
        }
        $this->db->exec('UPDATE work_schedule SET ready_at = ready_at + 1');
        $this->rejectRestore($this->audit->verify(...), 'Restored transfer schedule differs from its outbox.');
    }

    private function assertOutboxDeadline(int $due): void
    {
        $row = $this->db->query("SELECT failures, lease, ready_at FROM work_schedule WHERE kind='transfer'")->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['failures' => 0, 'lease' => null, 'ready_at' => $due], $row);
        $this->acceptRestore($this->audit->verify(...));
    }

    public function testAHostOverrideCannotBypassAFutureDeliveryLease(): void
    {
        $now = max($this->app->clock->now(), $this->db->query('SELECT work_time()')->fetchColumn());
        $outbox = new TransferOutbox($this->app->players->store, new Clock($now));
        self::assertNotNull($outbox->claim($this->id));
        $this->assertOutboxDeadline($now + 120);
        self::assertSame([], (new WorkSchedule($this->app->unit))->claim('transfer'));
        $this->db->exec("UPDATE work_schedule SET lease=repeat('a',32), ready_at=work_time()+30");
        $this->rejectRestore($this->audit->verify(...), 'Restored transfer schedule differs from its outbox.');
    }
}
