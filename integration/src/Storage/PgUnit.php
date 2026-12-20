<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use Closure;
use DomainException;
use PDO;
use P5ych0\CardGames\Table\TableTransaction;
use P5ych0\GameIntegration\Runtime\ExecutionOwner;
use P5ych0\GameIntegration\Runtime\Faults;
use P5ych0\GameLobby\Storage\Transaction as LobbyTransaction;
use P5ych0\GamePlayer\Storage\Transaction as PlayerTransaction;
use Throwable;

/** One request/job owns this connection. Inner services use savepoints, never commit the outer operation. */
final class PgUnit implements TableTransaction, LobbyTransaction, PlayerTransaction
{
    private int $depth = 0;
    private bool $readOnly = false;
    private ?string $owner = null;
    private readonly int $process;

    public function __construct(private readonly PDO $pdo, public readonly Faults $faults = new Faults(),
        private readonly ExecutionOwner $owners = new ExecutionOwner())
    {
        (new Isolation($pdo))->requireCurrent();
        $this->process = getmypid();
    }

    public function active(): bool
    {
        return $this->depth > 0;
    }

    public function writing(): bool
    {
        return $this->active() && !$this->readOnly;
    }

    public function requireOwner(): void
    {
        if ($this->process !== getmypid() || ($this->active() && $this->owner !== $this->owners->current())) {
            throw new DomainException('Another process, coroutine or Fiber owns this transaction connection.');
        }
    }

    public function requireWrite(): void
    {
        $this->requireOwner();
        if (!$this->writing()) {
            throw new DomainException('A write or lock requires an active transaction.');
        }
    }

    public function connection(): PDO
    {
        $this->requireOwner();

        return $this->pdo;
    }

    public function run(Closure $operation): mixed
    {
        return $this->scope($operation, !$this->active(), $this->readOnly);
    }

    /** Use a private snapshot or join the caller under a savepoint with writes and locks disabled in this unit. */
    public function project(Closure $operation): mixed
    {
        $this->requireOwner();

        return $this->scope($operation, !$this->pdo->inTransaction(), true);
    }

    private function scope(Closure $operation, bool $outer, bool $readOnly): mixed
    {
        $this->requireOwner();
        $previous = $this->readOnly;
        $savepoint = 'scope_'.$this->depth;
        $this->begin($outer, $savepoint);
        $this->owner = $this->owners->current();
        $this->readOnly = $readOnly;
        ++$this->depth;
        try {
            if ($outer && $readOnly) {
                $this->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            }
            $result = $operation();
            $this->commit($outer, $savepoint);

            return $result;
        } catch (Throwable $error) {
            $this->rollback($outer, $savepoint);
            throw $error;
        } finally {
            --$this->depth;
            $this->readOnly = $previous;
            if (!$this->active()) {
                $this->owner = null;
            }
        }
    }

    /** Never upgrade or finish a transaction belonging to a caller. */
    public function readSnapshot(Closure $operation): mixed
    {
        $this->requireOwner();
        if ($this->active() || $this->pdo->inTransaction()) {
            throw new DomainException('A read snapshot requires a separate transaction.');
        }

        return $this->scope($operation, true, true);
    }

    private function begin(bool $outer, string $savepoint): void
    {
        if ($outer) {
            $this->pdo->beginTransaction();
            $this->pdo->exec("SET LOCAL lock_timeout = '10s'");
            $this->pdo->exec("SET LOCAL statement_timeout = '30s'");
        } else {
            $this->pdo->exec('SAVEPOINT '.$savepoint);
        }
    }

    private function commit(bool $outer, string $savepoint): void
    {
        if ($outer) {
            if ($this->writing()) {
                $this->faults->hit('before-commit');
            }
            $this->pdo->commit();
        } else {
            $this->pdo->exec('RELEASE SAVEPOINT '.$savepoint);
        }
    }

    private function rollback(bool $outer, string $savepoint): void
    {
        if (!$this->pdo->inTransaction()) {
            return;
        }
        if ($outer) {
            $this->pdo->rollBack();
        } else {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);
            $this->pdo->exec('RELEASE SAVEPOINT '.$savepoint);
        }
    }

    public function lock(string $scope, string $id, bool $shared = false): void
    {
        $this->requireWrite();
        $function = $shared ? 'pg_advisory_xact_lock_shared' : 'pg_advisory_xact_lock';
        $statement = $this->pdo->prepare('SELECT '.$function.'(hashtextextended(?, 0))');
        $statement->execute([json_encode([$scope, $id], JSON_THROW_ON_ERROR)]);
    }
}
