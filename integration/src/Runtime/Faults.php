<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Runtime;

use RuntimeException;

/** Request-owned deterministic failure injection; empty in ordinary application use. */
final class Faults
{
    private ?string $pending = null;

    public function arm(string $point): void
    {
        $this->pending = $point;
    }

    public function hit(string $point): void
    {
        if ($this->pending === $point) {
            $this->pending = null;
            throw new RuntimeException('Injected fault at '.$point);
        }
    }
}
