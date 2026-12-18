<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

enum RuleScope: string
{
    case Property = 'property';
    case Player = 'player';
}
