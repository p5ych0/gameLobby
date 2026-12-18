<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Runtime;

final readonly class SystemClock implements Clock
{
    public function now(): int
    {
        return time();
    }
}
