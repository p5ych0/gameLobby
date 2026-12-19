<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use PDOStatement;

final class MixedListingStatement extends PDOStatement
{
    protected function __construct(private readonly MixedListingCounter $counter)
    {
    }

    public function execute(?array $params = null): bool
    {
        ++$this->counter->queries;

        return parent::execute($params);
    }
}
