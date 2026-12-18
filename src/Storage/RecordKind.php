<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Storage;

enum RecordKind: string
{
    case Lobby = 'lobby';
    case Room = 'room';
    case Item = 'item';
    case Placement = 'placement';
}
