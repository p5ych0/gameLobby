<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\WorkSchedule;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;

final class WorkStartLeaseTest extends IntegrationTestCase
{
    public function testStartRenewsOnlyUnexpiredCurrentOwnership(): void
    {
        $db = $this->app->unit->connection();
        $db->exec("INSERT INTO work_schedule(kind,subject,ready_at) VALUES ('maintenance','a',work_time())");
        $queue = new WorkSchedule($this->app->unit);
        [$first] = $queue->claim('maintenance');
        $db->exec('UPDATE work_schedule SET ready_at = work_time() + 15');
        self::assertTrue($queue->start($first));
        self::assertGreaterThanOrEqual(29, $db->query('SELECT ready_at - work_time() FROM work_schedule')->fetchColumn());
        $this->reject(fn (): mixed => $this->app->unit->run(fn (): bool => $queue->start($first)), DomainException::class);
        $db->exec('UPDATE work_schedule SET ready_at = work_time()');
        self::assertFalse($queue->start($first));
        $queue->checked($first, time());
        $queue->failed($first);
        self::assertSame(0, $db->query('SELECT failures FROM work_schedule')->fetchColumn());
        $other = new WorkSchedule(new PgUnit((new Connection())->open()));
        [$next] = $other->claim('maintenance');
        self::assertNotSame($first['lease'], $next['lease']);
        self::assertFalse($queue->start($first));
        $queue->checked($first, time());
        $queue->failed($first);
        self::assertSame($next['lease'], $db->query('SELECT lease FROM work_schedule')->fetchColumn());
        self::assertTrue($other->start($next));
        self::assertSame([], $queue->claim('maintenance'));
    }

    public function testClaimsKeepDeadlinePriorityBeforeLexicalIdentity(): void
    {
        $db = $this->app->unit->connection();
        $db->exec("INSERT INTO work_schedule(kind,subject,ready_at) VALUES
            ('maintenance','a',work_time()-1),('maintenance','b',work_time()-10),('maintenance','c',work_time()-10)");
        $queue = new WorkSchedule($this->app->unit);
        self::assertSame(['b', 'c', 'a'], array_column($queue->claim('maintenance'), 'subject'));
    }
}
