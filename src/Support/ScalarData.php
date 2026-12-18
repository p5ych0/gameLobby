<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Support;

use InvalidArgumentException;

/** Copy data recursively, breaking references and rejecting executable or shared objects. */
final readonly class ScalarData
{
    public static function copy(array $value, int $depth = 0): array
    {
        if ($depth > 32) {
            throw new InvalidArgumentException('Data nesting exceeds the supported depth.');
        }
        $copy = [];
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $copy[$key] = self::copy($item, $depth + 1);
            } elseif ($item === null || is_bool($item) || is_int($item) || is_string($item) || (is_float($item) && is_finite($item))) {
                $copy[$key] = $item;
            } else {
                throw new InvalidArgumentException('Only finite scalar data and arrays may cross a persistence boundary.');
            }
        }

        return $copy;
    }
}
