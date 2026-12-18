<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

final readonly class Bounds
{
    public function __construct(public int $minimum, public int $maximum)
    {
        if ($minimum < 0 || $minimum > $maximum) {
            throw new PolicyViolation('invalid_quota', 'items');
        }
    }

    public function toArray(): array
    {
        return ['min' => $this->minimum, 'max' => $this->maximum];
    }
}
