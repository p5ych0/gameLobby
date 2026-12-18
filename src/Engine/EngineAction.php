<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

final readonly class EngineAction
{
    public function __construct(public string $id, public string $label, public ActionPurpose $purpose)
    {
    }
}
