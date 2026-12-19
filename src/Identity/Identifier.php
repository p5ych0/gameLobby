<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Identity;

use InvalidArgumentException;

abstract readonly class Identifier
{
    final public function __construct(public string $value)
    {
        if ($value === '' || strlen($value) > 128 || preg_match('/(?:^\\p{White_Space}|\\p{White_Space}$)/uD', $value) === 1 || !mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f]/', $value) === 1
        ) {
            throw new InvalidArgumentException('Identifiers require 1 to 128 bytes of printable UTF-8 without surrounding whitespace.');
        }
    }
}
