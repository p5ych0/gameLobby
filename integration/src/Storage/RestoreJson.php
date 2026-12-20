<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

/** PostgreSQL text cannot represent decoded NUL in arbitrary journal correlations. */
final class RestoreJson
{
    // Only for testing key uniqueness and extracting the top-level number, never for hydration.
    // Protect literal backslashes first. Encode SOH as SOH SOH and NUL as SOH STX to keep keys distinct.
    public const string SAFE = <<<'SQL'
        (CASE WHEN strpos(document, '\u0000') = 0 THEN document
            ELSE replace(replace(replace(document, '\\', '\u005c'), '\u0001', '\u0001\u0001'), '\u0000', '\u0001\u0002')
        END)
        SQL;
}
