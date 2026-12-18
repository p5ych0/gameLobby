<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

enum ValueType: string
{
    case Integer = 'integer';
    case Text = 'text';
    case Boolean = 'boolean';

    public function accepts(mixed $value): bool
    {
        return match ($this) {
            self::Integer => is_int($value),
            self::Text => is_string($value) && $value !== '',
            self::Boolean => is_bool($value),
        };
    }
}
