<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use Fiber;
use P5ych0\GameIntegration\Storage\Isolation;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use RuntimeException;
use Swoole\Coroutine;

use function Swoole\Coroutine\run;

final class RuntimeIsolationTest extends IntegrationTestCase
{
    public function testAFiberCannotUseAnotherRequestsOpenConnection(): void
    {
        $unit = $this->app->unit;
        $fiber = new Fiber(static function () use ($unit): void {
            $unit->run(static function (): void {
                Fiber::suspend();
            });
        });
        $fiber->start();
        $this->reject(fn (): mixed => $unit->connection(), DomainException::class);
        $fiber->resume();
        self::assertFalse($unit->active());
        self::assertSame(1, (int) $unit->connection()->query('SELECT 1')->fetchColumn());
    }

    public function testSwooleCoroutinesCannotShareALiveTransaction(): void
    {
        if (!extension_loaded('swoole')) {
            self::markTestSkipped('This additional runtime check requires Swoole; it does not claim a Laravel Octane deployment.');
        }
        $unit = $this->app->unit;
        $rejected = false;
        run(static function () use ($unit, &$rejected): void {
            $unit->run(static function () use ($unit, &$rejected): void {
                Coroutine::create(static function () use ($unit, &$rejected): void {
                    try {
                        $unit->connection();
                    } catch (DomainException) {
                        $rejected = true;
                    }
                });
            });
        });
        self::assertTrue($rejected);
        self::assertFalse($unit->active());
    }

    public function testBaselineRefusesAnExistingDatabase(): void
    {
        $this->expectException(RuntimeException::class);
        (new Isolation($this->app->unit->connection()))->initialize('CREATE TABLE unexpected (id integer)');
    }
}
