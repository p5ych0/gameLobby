<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Policy\RuleStage;

enum ActionPurpose: string
{
    case Enter = 'enter';
    case Prepare = 'prepare';
    case Start = 'start';
    case Play = 'play';
    case Exit = 'exit';
    case Manage = 'manage';

    public function stage(): RuleStage
    {
        return match ($this) {
            self::Enter => RuleStage::Enter,
            self::Start => RuleStage::Start,
            self::Exit => RuleStage::Exit,
            self::Manage => RuleStage::Configure,
            default => RuleStage::Action,
        };
    }

    public function admission(): bool
    {
        return in_array($this, [self::Enter, self::Prepare, self::Start], true);
    }
}
