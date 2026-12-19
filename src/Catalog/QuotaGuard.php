<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use P5ych0\GameLobby\Policy\PolicyViolation;
use P5ych0\GameLobby\Policy\RoomPolicy;

final readonly class QuotaGuard
{
    public function check(RoomPolicy $policy, array $items, bool $minimum): void
    {
        $counts = [];
        $available = [];
        $total = 0;
        $operating = 0;
        foreach ($items as $item) {
            if ($item->status === ItemStatus::Removed) {
                continue;
            }
            $engine = $item->terms->spec->engineId;
            ++$total;
            $counts[$engine] = ($counts[$engine] ?? 0) + 1;
            // Busy items with no compatible future terms will suspend when they finish.
            if ($item->status === ItemStatus::Active && ($item->accepting || $item->pending !== null)) {
                ++$operating;
                $available[$engine] = ($available[$engine] ?? 0) + 1;
            }
        }
        if ($total > $policy->quota->maximum || ($minimum && $operating < $policy->quota->minimum)) {
            throw new PolicyViolation('room_quota', 'items');
        }
        foreach ($counts as $engine => $count) {
            if ($count > ($policy->engines[$engine]->quota->maximum ?? 0)) {
                throw new PolicyViolation('engine_quota', 'engines.'.$engine);
            }
        }
        foreach ($policy->engines as $engine => $terms) {
            if ($minimum && ($available[$engine] ?? 0) < $terms->quota->minimum) {
                throw new PolicyViolation('engine_minimum', 'engines.'.$engine);
            }
        }
    }
}
