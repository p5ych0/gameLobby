<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\WorkSchedule;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use PDO;

final class WorkScheduleTest extends IntegrationTestCase
{
    public function testAProfileWakeSurvivesStaleCompletionAndFailure(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->act('holdem-one', $s->second, 'join', ['seat' => 2]);
        $db = $this->app->unit->connection();
        $queue = new WorkSchedule($this->app->unit);
        self::assertSame(2000000600, $db->query('SELECT deadline FROM work_schedule')->fetchColumn());
        self::assertSame([], $queue->claim('maintenance'));
        $this->app->players->profiles->changeStatus($s->second->player, ProfileStatus::Blocked);
        [$job] = $queue->claim('maintenance');
        self::assertSame('holdem-one', $queue->item($job['subject']));
        self::assertSame([], $queue->claim('maintenance'));
        $this->app->players->profiles->changeStatus($s->second->player, ProfileStatus::Active);
        $queue->checked($job, time());
        $queue->failed($job);
        [$fresh] = $queue->claim('maintenance');
        self::assertNotSame($job['lease'], $fresh['lease']);
        $queue->checked($fresh, time());
        self::assertSame([], $queue->claim('maintenance'));
        self::assertTrue($db->query('SELECT ready_at BETWEEN work_time() + 1700 AND work_time() + 3600 FROM work_schedule')->fetchColumn());
        $s->act('holdem-one', $s->second, 'leave');
        self::assertSame(0, $db->query('SELECT count(*) FROM work_schedule')->fetchColumn());
    }

    public function testGrantExpiringDuringAnUnchangedCheckIsAlreadyDueAgain(): void
    {
        $this->table();
        $this->scenario->act('holdem-one', $this->scenario->second, 'join', ['seat' => 2]);
        $db = $this->app->unit->connection();
        $deadline = $db->query('SELECT work_time()')->fetchColumn();
        $db->prepare("INSERT INTO room_grants(room_id,recipient,expires_at) VALUES ('mixed','1002',?)")->execute([$deadline]);
        $db->exec('UPDATE work_schedule SET ready_at = work_time()');
        $queue = new WorkSchedule($this->app->unit);
        [$job] = $queue->claim('maintenance');
        $queue->checked($job, $deadline - 1);
        self::assertSame($deadline, $db->query('SELECT ready_at FROM work_schedule')->fetchColumn());
        [$next] = $queue->claim('maintenance');
        $queue->checked($next, $deadline);
        self::assertSame([], $queue->claim('maintenance'));
    }

    public function testConcurrentSelectorsSkipLockedRowsAndResumeFailedWorkWithBoundedBackoff(): void
    {
        $db = $this->app->unit->connection();
        $db->exec("INSERT INTO work_schedule(kind, subject, ready_at)
            SELECT 'maintenance', n::text, work_time() - 70 + n FROM generate_series(1, 65) n");
        $other = new WorkSchedule(new PgUnit((new Connection())->open()));
        $queue = new WorkSchedule($this->app->unit);
        $this->app->unit->run(function () use ($db, $other, $queue): void {
            $db->query("SELECT * FROM work_schedule WHERE subject = '1' FOR UPDATE");
            $this->reject(fn (): array => $queue->claim('maintenance'), DomainException::class);
            $claimed = array_column($other->claim('maintenance'), 'subject');
            sort($claimed, SORT_NUMERIC);
            self::assertSame(array_map('strval', range(2, 9)), $claimed);
        });
        $batch = $queue->claim('maintenance');
        self::assertContains('1', array_column($batch, 'subject'));
        $queue->failed($batch[3]);
        $this->assertBackoff($db, 1, 2);
        $rest = [];
        while (($page = $other->claim('maintenance')) !== []) {
            $rest = [...$rest, ...array_column($page, 'subject')];
        }
        self::assertCount(49, array_unique($rest));
        self::assertContains('65', $rest);
        $db->exec('UPDATE work_schedule SET failures = 10, ready_at = work_time() WHERE failures = 1');
        [$retry] = $other->claim('maintenance');
        self::assertSame($batch[3]['subject'], $retry['subject']);
        $other->failed($retry);
        $this->assertBackoff($db, 11, 300);
    }

    private function assertBackoff(PDO $db, int $attempt, int $seconds): void
    {
        $result = $db->query("SELECT failures, ready_at - work_time() AS delay FROM work_schedule WHERE failures > 0")->fetch(PDO::FETCH_ASSOC);
        self::assertSame($attempt, $result['failures']);
        self::assertGreaterThanOrEqual($seconds - 1, $result['delay']);
        self::assertLessThanOrEqual($seconds, $result['delay']);
    }
}
