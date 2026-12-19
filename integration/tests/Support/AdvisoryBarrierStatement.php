<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use Closure;
use PDOStatement;

/** Test-only barrier after a real advisory lock has been acquired. */
final class AdvisoryBarrierStatement extends PDOStatement
{
    protected function __construct(private readonly Closure $barrier)
    {
    }

    public function execute(?array $params = null): bool
    {
        $result = parent::execute($params);
        if (str_contains($this->queryString, 'SELECT pg_advisory_xact_lock(')) {
            ($this->barrier)($params[0]);
        }

        return $result;
    }
}
