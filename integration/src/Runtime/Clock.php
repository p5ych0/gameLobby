<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Runtime;

use P5ych0\CardGames\Runtime\Clock as CardClock;
use P5ych0\GameLobby\Runtime\Clock as LobbyClock;
use P5ych0\GamePlayer\Runtime\Clock as PlayerClock;

final readonly class Clock implements CardClock, LobbyClock, PlayerClock
{
    public function __construct(private ?int $fixed = null)
    {
    }

    public function now(): int
    {
        return $this->fixed ?? time();
    }
}
