<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests\Support;

use Closure;
use DomainException;
use P5ych0\GameLobby\Policy\PolicyViolation;
use PHPUnit\Framework\TestCase;

abstract class LobbyTestCase extends TestCase
{
    protected function reject(Closure $operation, ?string $reason = null): void
    {
        try {
            $operation();
        } catch (DomainException $error) {
            if ($reason !== null) {
                self::assertInstanceOf(PolicyViolation::class, $error);
                self::assertSame($reason, $error->reason);
            } else {
                self::assertNotSame('', $error->getMessage());
            }

            return;
        }
        self::fail('An invalid operation was accepted.');
    }
}
