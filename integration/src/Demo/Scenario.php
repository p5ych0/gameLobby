<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Demo;

use Composer\InstalledVersions;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\Assets;
use P5ych0\GamePlayer\Funds\Balance;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Profile\PlayerProfile;
use P5ych0\GamePlayer\Transfer\TransferRequest;

final readonly class Scenario
{
    public PlayerContext $first;
    public PlayerContext $second;

    public function __construct(public Application $app)
    {
        $this->first = new PlayerContext(new PlayerId('1001'), 'device-one');
        $this->second = new PlayerContext(new PlayerId('1002'), 'device-two');
    }

    public function seed(int $chips = 1500): void
    {
        $this->player($this->first, 'Ada', $chips);
        $this->player($this->second, 'Bohdan', $chips);
        $actor = $this->app->players->access->current($this->first);
        $this->app->lobby->rooms->createLobby(new LobbyId('demo-lobby'), 'Independent games', $actor);
        $this->room('mixed');
    }

    public function player(PlayerContext $actor, string $name, int $chips): void
    {
        $this->app->players->profiles->create(new PlayerProfile($actor->player, $name));
        if ($chips > 0) {
            $request = new TransferRequest(new OperationId('initial-'.hash('sha256', $actor->player->value)), $actor->player,
                (new Assets())->whole(new AssetId('CHIP'), $chips), $this->app->players->provider->id());
            $this->app->players->funds->topUp($request, $this->app->players->provider);
            $this->app->players->worker->dispatch($request->id);
        }
    }

    public function room(string $id): void
    {
        $data = json_decode(file_get_contents(InstalledVersions::getInstallPath('p5ych0/gamelobby').'/examples/'.$id.'.json'), true, 64, JSON_THROW_ON_ERROR);
        $policy = $this->app->lobby->policies->parse($data);
        $this->app->lobby->rooms->create(new RoomId($id), new LobbyId('demo-lobby'), $id, $policy, $this->app->players->access->current($this->first));
    }

    public function add(string $id = 'holdem-one', string $engine = 'cards', string $profile = 'holdem',
        array $fields = ['buyInChips' => 600, 'hands' => 1], string $roomId = 'mixed'): array
    {
        $room = $this->app->lobby->views->room(new RoomId($roomId), $this->app->players->access->current($this->first));

        return $this->app->commands->execute($this->first, new CommandEnvelope(new OperationId('add-'.$id), $roomId, CommandKind::AddItem,
            roomRevision: $room->revision, arguments: ['itemId' => $id, 'instanceId' => 'table-'.$id, 'spec' => (new ItemSpec($engine, $profile, $fields))->toArray()]));
    }

    public function open(string $roomId = 'mixed'): array
    {
        $room = $this->app->lobby->views->room(new RoomId($roomId), $this->app->players->access->current($this->first));

        return $this->app->commands->execute($this->first, new CommandEnvelope(new OperationId('open-'.$roomId), $roomId,
            CommandKind::OpenRoom, roomRevision: $room->revision));
    }

    public function envelope(string $id, PlayerContext $actor, string $action, array $arguments = [], ?string $commandId = null): CommandEnvelope
    {
        $view = $this->app->lobby->views->item(new ItemId($id), $this->app->players->access->current($actor));
        if ($action === 'join') {
            $arguments += ['invite' => null];
        }
        if ($action === 'act') {
            $arguments += ['session_revision' => $view->engine->data['session_revision']];
        }

        return new CommandEnvelope(new OperationId($commandId ?? 'engine-'.$id.'-'.$view->revision), $id, CommandKind::Engine,
            itemRevision: $view->revision, engineRevision: $view->engine->revision, sessionId: $view->engine->data['session_id'] ?? null,
            arguments: ['instanceId' => $view->engine->id->value, 'action' => $action, 'arguments' => $arguments]);
    }

    public function act(string $id, PlayerContext $actor, string $action, array $arguments = [], ?string $commandId = null): array
    {
        return $this->app->commands->execute($actor, $this->envelope($id, $actor, $action, $arguments, $commandId));
    }

    public function start(string $id = 'holdem-one'): array
    {
        $this->act($id, $this->first, 'join', ['seat' => 2]);
        $this->act($id, $this->second, 'join', ['seat' => 5]);
        $this->act($id, $this->first, 'ready');
        $this->act($id, $this->second, 'ready');

        return $this->act($id, $this->first, 'start');
    }

    public function balance(PlayerContext $actor): Balance
    {
        return $this->app->players->funds->balance($actor->player, new AssetId('CHIP'));
    }

    public function withdraw(PlayerContext $actor, int $chips, string $id): TransferRequest
    {
        $request = new TransferRequest(new OperationId($id), $actor->player, (new Assets())->whole(new AssetId('CHIP'), $chips),
            $this->app->players->provider->id());
        $this->app->players->funds->withdraw($request, $this->app->players->provider);

        return $request;
    }
}
