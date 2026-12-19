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
use P5ych0\GamePlayer\Funds\MoneyBook;
use P5ych0\GamePlayer\Funds\PlayRequest;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Transfer\Direction;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GamePlayer\Transfer\TransferResult;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use P5ych0\GamePlayer\Transfer\VerifiedProviderEvent;

final readonly class RaceTask
{
    public function __construct(private Application $app)
    {
    }

    public function execute(array $data): void
    {
        $actor = new PlayerContext(new PlayerId($data['player'] ?? '1001'), $data['controller'] ?? 'device-one');
        match ($data['kind']) {
            'create-room' => (new Scenario($this->app))->room($data['room']),
            'status' => $this->app->players->profiles->changeStatus($actor->player, ProfileStatus::from($data['status'])),
            'activate-reserve' => $this->app->players->reserves->activate(PlayRequest::fromArray($data['request']), $data['matchId']),
            'confirm-top-up' => $this->confirm($data),
            'top-up' => $this->app->players->funds->topUp(TransferRequest::fromArray($data['request']), $this->app->players->provider),
            'dispatch' => $this->app->players->worker->dispatch(new OperationId($data['id'])),
            'resolve' => $this->app->players->provider->resolve(new OperationId($data['id']), TransferStatus::from($data['status'])),
            'compensate' => (new MoneyBook($this->app->players->store))->compensate(
                new OperationId($data['original']), new OperationId($data['id']), $this->app->clock->now()),
            'command' => $this->app->commands->execute($actor, (new CommandData())->decode($data['command'])),
            'withdraw' => (new Scenario($this->app))->withdraw($actor, $data['chips'], $data['id']),
            'settlement-replay' => (new SettlementReplay())->run($this->app, $data['result'], $data['reverse']),
            'settle' => $this->app->settlements->run($data['matchId']),
            'expire' => (new TableMaintenance($this->app->cards->runtime, new CatalogRepository(new PgCatalogStore($this->app->unit))))->expire(new ItemId($data['itemId'])),
            default => throw new DomainException('Unknown race task.'),
        };
    }

    private function confirm(array $data): void
    {
        $request = TransferRequest::fromArray($data['request']);
        $result = new TransferResult($request, Direction::TopUp, TransferStatus::from($data['status']), $data['reference']);
        $event = isset($data['event']) ? VerifiedProviderEvent::authenticated($request->providerId, $data['event']) : null;
        $this->app->players->finalizer->confirm($result, $event);
    }
}
