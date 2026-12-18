<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

enum ItemStatus: string
{
    case Reserved = 'reserved';
    case Active = 'active';
    case Suspended = 'suspended';
    case Draining = 'draining';
    case Removed = 'removed';
}
