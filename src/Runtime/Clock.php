<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Runtime;

interface Clock
{
    public function now(): int;
}
