<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

final readonly class EngineCapabilities
{
    public function __construct(public bool $seats, public bool $entryAmount, public bool $draining)
    {
    }
}
