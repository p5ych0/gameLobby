<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

final readonly class CommandResult
{
    public function __construct(public ItemView $view)
    {
    }
}
