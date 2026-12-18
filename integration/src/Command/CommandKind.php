<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

enum CommandKind: string
{
    case AddItem = 'add-item';
    case ConfigureItem = 'configure-item';
    case RemoveItem = 'remove-item';
    case OpenRoom = 'open-room';
    case PauseRoom = 'pause-room';
    case CloseRoom = 'close-room';
    case ConfigureRoom = 'configure-room';
    case Invite = 'invite';
    case Revoke = 'revoke';
    case Engine = 'engine';

    public function itemTarget(): bool
    {
        return in_array($this, [self::ConfigureItem, self::RemoveItem, self::Engine], true);
    }
}
