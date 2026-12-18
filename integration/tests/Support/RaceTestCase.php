<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GamePlayer\Profile\PlayerContext;

abstract class RaceTestCase extends IntegrationTestCase
{
    protected function command(CommandEnvelope $command, PlayerContext $actor, int $time = 2000000000): array
    {
        return ['kind' => 'command', 'command' => (new CommandData())->encode($command), 'player' => $actor->player->value,
            'controller' => $actor->controllerId, 'time' => $time];
    }

    protected function successes(array $results, int $expected): void
    {
        foreach ($results as $result) {
            self::assertNotContains($result['code'] ?? null, ['40P01', '55P03', '57014'], 'A race must not end in a deadlock or timeout.');
        }
        self::assertCount($expected, array_filter($results, static fn (array $result): bool => $result['ok']));
    }

    protected function countRows(string $table): int
    {
        return (int) $this->app->unit->connection()->query('SELECT count(*) FROM '.$table)->fetchColumn();
    }
}
