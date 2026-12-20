<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

/** Compare decoded fields without depending on JSON object key order or coercing scalar types. */
final readonly class RestoredFields
{
    public static function match(array $expected, array $actual): bool
    {
        if (count($expected) !== count($actual)) {
            return false;
        }
        foreach ($expected as $key => $value) {
            if (!array_key_exists($key, $actual)) {
                return false;
            }
            if (is_array($value)) {
                if (!is_array($actual[$key]) || !self::match($value, $actual[$key])) {
                    return false;
                }
            } elseif ($actual[$key] !== $value) {
                return false;
            }
        }

        return true;
    }
}
