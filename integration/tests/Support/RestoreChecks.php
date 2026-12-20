<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use DomainException;
use PDO;

/** Every repeat must leave the business tables, isolation guard and non-transactional allocator unchanged. */
trait RestoreChecks
{
    protected function acceptRestore(callable $verify): void
    {
        $this->repeatRestore($verify, null);
    }

    protected function rejectRestore(callable $verify, string $message): void
    {
        $this->repeatRestore($verify, $message);
    }

    private function repeatRestore(callable $verify, ?string $message): void
    {
        $unit = $this->app->unit;
        $pdo = $unit->connection();
        $digest = new DatabaseDigest($pdo);
        $before = $digest->all();
        $allocator = $this->allocatorState($pdo);
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            try {
                $verify();
                self::assertNull($message, 'Accepted inconsistent restored state.');
            } catch (DomainException $error) {
                self::assertSame($message, $error->getMessage());
            } finally {
                self::assertFalse($pdo->inTransaction());
                self::assertFalse($unit->active());
                self::assertSame($allocator, $this->allocatorState($pdo));
                self::assertSame($before, $digest->all());
            }
        }
    }

    private function allocatorState(PDO $pdo): array
    {
        return $pdo->query("SELECT s.*, p.* FROM history_sequence s
            JOIN pg_sequence p ON p.seqrelid = 'history_sequence'::regclass")->fetch(PDO::FETCH_ASSOC);
    }
}
