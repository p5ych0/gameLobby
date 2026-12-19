<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use PDO;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class WorkScheduleLockWaitTest extends IntegrationTestCase
{
    public static function operations(): array
    {
        return [['start'], ['checked'], ['failed']];
    }

    #[DataProvider('operations')]
    public function testExpiryDuringRowLockWaitCannotAuthorizeOrAcknowledgeWork(string $operation): void
    {
        $db = $this->app->unit->connection();
        $db->exec("INSERT INTO work_schedule(kind,subject,ready_at,lease)
            VALUES ('maintenance','lock-wait',work_time()+3,'original-token')");
        $before = $db->query('SELECT * FROM work_schedule')->fetch(PDO::FETCH_ASSOC);
        $db->beginTransaction();
        $db->query('SELECT * FROM work_schedule FOR UPDATE')->fetchAll();
        $child = proc_open([PHP_BINARY, __DIR__.'/Support/work-lease-wait.php', $operation], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            $this->awaitBlocked($db, $before['ready_at']);
            while ($db->query('SELECT work_time()')->fetchColumn() < $before['ready_at']) {
                usleep(10000);
            }
            $db->commit();
            stream_set_timeout($pipes[1], 10);
            $result = json_decode(stream_get_contents($pipes[1]), true, 8, JSON_THROW_ON_ERROR);
            fclose($pipes[1]);
            self::assertSame(0, proc_close($child));
            if ($operation === 'start') {
                self::assertFalse($result['started']);
            }
            self::assertSame($before, $db->query('SELECT * FROM work_schedule')->fetch(PDO::FETCH_ASSOC));
        } finally {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if (is_resource($child)) {
                proc_terminate($child, 9);
                proc_close($child);
            }
        }
    }

    #[DataProvider('operations')]
    public function testReplacementDuringRowLockWaitPreservesTheNewOwner(string $operation): void
    {
        $db = $this->app->unit->connection();
        $db->exec("INSERT INTO work_schedule(kind,subject,ready_at,lease)
            VALUES ('maintenance','lock-wait',work_time()+20,'original-token')");
        $expiry = $db->query('SELECT ready_at FROM work_schedule')->fetchColumn();
        $db->beginTransaction();
        $db->query('SELECT * FROM work_schedule FOR UPDATE')->fetchAll();
        $child = proc_open([PHP_BINARY, __DIR__.'/Support/work-lease-wait.php', $operation], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($child);
        try {
            $this->awaitBlocked($db, $expiry);
            $db->exec("UPDATE work_schedule SET lease='replacement-token', ready_at=work_time()+30");
            $replacement = $db->query('SELECT * FROM work_schedule')->fetch(PDO::FETCH_ASSOC);
            $db->commit();
            stream_set_timeout($pipes[1], 10);
            $result = json_decode(stream_get_contents($pipes[1]), true, 8, JSON_THROW_ON_ERROR);
            fclose($pipes[1]);
            self::assertSame(0, proc_close($child));
            if ($operation === 'start') {
                self::assertFalse($result['started']);
            }
            self::assertSame($replacement, $db->query('SELECT * FROM work_schedule')->fetch(PDO::FETCH_ASSOC));
        } finally {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if (is_resource($child)) {
                proc_terminate($child, 9);
                proc_close($child);
            }
        }
    }

    private function awaitBlocked(PDO $db, int $expiry): void
    {
        do {
            $db->query('SELECT pg_stat_clear_snapshot()');
            $blocked = $db->query("SELECT count(*) FROM pg_stat_activity
                WHERE application_name='work-lease-wait' AND wait_event_type='Lock'")->fetchColumn();
            if ($blocked > 0) {
                self::assertLessThan($expiry, $db->query('SELECT work_time()')->fetchColumn());

                return;
            }
            usleep(10000);
        } while ($db->query('SELECT work_time()')->fetchColumn() < $expiry);
        self::fail('Worker did not wait for the row lock before lease expiry.');
    }
}
