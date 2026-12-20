<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use Closure;
use PDOStatement;

/** Interleave a second connection before or just after the table read. */
final class PlacementReadBarrierStatement extends PDOStatement
{
    protected function __construct(private readonly Closure $change, private readonly bool $after = false)
    {
    }

    public function execute(?array $params = null): bool
    {
        $table = str_contains($this->queryString, 'FROM game_tables') && str_contains($this->queryString, 'document');
        if ($table && !$this->after) {
            ($this->change)();
        }
        $result = parent::execute($params);
        if ($table && $this->after) {
            ($this->change)();
        }

        return $result;
    }
}
