<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use DomainException;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;

final readonly class RaceTask
{
    public function __construct(private Application $app)
    {
    }

    public function execute(array $data): void
    {
        $actor = new PlayerContext(new PlayerId($data['player'] ?? '1001'), $data['controller'] ?? 'device-one');
        match ($data['kind']) {
            'command' => $this->app->commands->execute($actor, (new CommandData())->decode($data['command'])),
            'withdraw' => (new Scenario($this->app))->withdraw($actor, $data['chips'], $data['id']),
            'settle' => $this->app->settlements->run($data['matchId']),
            'expire' => (new TableMaintenance($this->app->cards->runtime, new CatalogRepository(new PgCatalogStore($this->app->unit))))->expire(new ItemId($data['itemId'])),
            default => throw new DomainException('Unknown race task.'),
        };
    }
}
