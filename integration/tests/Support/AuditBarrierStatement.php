<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use Closure;
use PDO;
use PDOStatement;

final class AuditBarrierStatement extends PDOStatement
{
    private bool $journal = false;

    protected function __construct(private readonly Closure $barrier)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->journal = $this->queryString === 'FETCH FORWARD 256 FROM audit_journal'
            || (str_contains($this->queryString, 'SELECT id, document FROM player_records') && $params === ['journal']);

        return parent::execute($params);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        if ($this->journal && $rows !== []) {
            ($this->barrier)();
        }

        return $rows;
    }
}
