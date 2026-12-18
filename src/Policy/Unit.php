<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

enum Unit: string
{
    case Plain = 'plain';
    case Players = 'players';
    case WholeChips = 'whole_chips';
    case HalfChips = 'half_chips';
}
