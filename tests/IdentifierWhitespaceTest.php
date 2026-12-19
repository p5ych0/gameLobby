<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use InvalidArgumentException;
use P5ych0\GameLobby\Identity\ItemId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IdentifierWhitespaceTest extends TestCase
{
    public static function outerWhitespace(): array
    {
        $values = [];
        foreach ([0x0009, 0x000A, 0x000B, 0x000C, 0x000D, 0x0020, 0x0085,
            0x00A0, 0x1680, 0x2000, 0x2001, 0x2002,
            0x2003, 0x2004, 0x2005, 0x2006, 0x2007, 0x2008, 0x2009, 0x200A,
            0x2028, 0x2029, 0x202F, 0x205F, 0x3000] as $codepoint) {
            $space = mb_chr($codepoint, 'UTF-8');
            $values['leading '.$codepoint] = [$space.'op-42'];
            $values['trailing '.$codepoint] = ['op-42'.$space];
        }

        return $values;
    }

    #[DataProvider('outerWhitespace')]
    public function testRejectsOuterWhitespaceWithoutSilentlyTrimmingTheId(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ItemId($value);
    }

    public function testPreservesInteriorWhitespaceAndExactUtf8Bytes(): void
    {
        $value = "оп\u{00A0}42\u{202F}а";
        self::assertSame($value, (new ItemId($value))->value);
    }

    public function testByteLimitsAndInvalidUtf8AreRejectedWithoutNormalization(): void
    {
        foreach ([str_repeat('a', 128), str_repeat('Ж', 64), "a b", "a\u{200B}"] as $valid) {
            self::assertSame($valid, (new ItemId($valid))->value);
        }
        foreach (['', str_repeat('a', 129), str_repeat('Ж', 64).'a', "a\xFF", "a\0b", "a\x7Fb"] as $invalid) {
            try {
                new ItemId($invalid);
                self::fail('Invalid identifier accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }
}
