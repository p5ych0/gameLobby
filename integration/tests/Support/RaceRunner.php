<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use RuntimeException;

final readonly class RaceRunner
{
    public function run(array $left, array $right): array
    {
        $children = [];
        try {
            $children[] = new RaceChild($left);
            $children[] = new RaceChild($right);
            $ready = array_map(static fn (RaceChild $child): array => $child->read(), $children);
            if (($ready[0]['ready'] ?? false) !== true || ($ready[1]['ready'] ?? false) !== true
                || $ready[0]['process'] === $ready[1]['process'] || $ready[0]['connection'] === $ready[1]['connection']) {
                throw new RuntimeException('The race requires two independent processes and PostgreSQL connections at the barrier.');
            }
            foreach ($children as $child) {
                $child->release();
            }

            return array_map(static fn (RaceChild $child): array => $child->read(), $children);
        } finally {
            foreach ($children as $child) {
                $child->close();
            }
        }
    }
}
