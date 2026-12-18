<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use Closure;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\Isolation;
use PHPUnit\Framework\TestCase;
use Throwable;

abstract class IntegrationTestCase extends TestCase
{
    protected Application $app;
    protected Scenario $scenario;

    protected function setUp(): void
    {
        $pdo = (new Connection())->open();
        (new Isolation($pdo))->reset();
        $this->app = new Application($pdo, new Clock(2000000000));
        $this->scenario = new Scenario($this->app);
    }

    protected function table(int $chips = 1500): void
    {
        $this->scenario->seed($chips);
        $this->scenario->add();
        $this->scenario->open();
    }

    protected function reject(Closure $operation, ?string $class = null): void
    {
        try {
            $operation();
        } catch (Throwable $error) {
            if ($class !== null) {
                self::assertInstanceOf($class, $error);
            } else {
                self::assertNotSame('', $error->getMessage());
            }

            return;
        }
        self::fail('The invalid integration operation was accepted.');
    }

    protected function ready(): void
    {
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'join', ['seat' => 2]);
        $s->act('holdem-one', $s->second, 'join', ['seat' => 5]);
        $s->act('holdem-one', $s->first, 'ready');
        $s->act('holdem-one', $s->second, 'ready');
    }

    protected function finish(): string
    {
        $s = $this->scenario;
        $s->start();
        $result = $s->act('holdem-one', $s->first, 'act', ['action' => 'fold', 'arguments' => []]);

        return $result['engine']['data']['match_id'];
    }
}
