<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

enum RoomStatus: string
{
    case Draft = 'draft';
    case Open = 'open';
    case Paused = 'paused';
    case Closed = 'closed';
}
