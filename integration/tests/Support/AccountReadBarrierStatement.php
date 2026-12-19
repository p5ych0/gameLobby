<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use Closure;
use PDO;
use PDOStatement;

final class AccountReadBarrierStatement extends PDOStatement
{
    private bool $target = false;

    protected function __construct(private readonly string $account, private readonly Closure $barrier)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->target = str_contains($this->queryString, 'SELECT document FROM player_records')
            && $params === ['account', $this->account];

        return parent::execute($params);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $row = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        if ($this->target) {
            ($this->barrier)();
        }

        return $row;
    }
}
