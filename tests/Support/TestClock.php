<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests\Support;

use P5ych0\GameLobby\Runtime\Clock;

final class TestClock implements Clock
{
    public int $timestamp = 2000000000;

    public function now(): int
    {
        return $this->timestamp;
    }
}
