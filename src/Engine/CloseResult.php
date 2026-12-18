<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

final readonly class CloseResult
{
    public function __construct(public bool $closed)
    {
    }
}
