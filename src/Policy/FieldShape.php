<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

enum FieldShape: string
{
    case Scalar = 'scalar';
    case Set = 'set';
    case Interval = 'interval';
    case ScalarOrInterval = 'scalar_or_interval';
}
