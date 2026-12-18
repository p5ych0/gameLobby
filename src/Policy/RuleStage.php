<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

enum RuleStage: string
{
    case Open = 'open';
    case Add = 'add';
    case Configure = 'configure';
    case Enter = 'enter';
    case Start = 'start';
    case Action = 'action';
    case Exit = 'exit';
}
