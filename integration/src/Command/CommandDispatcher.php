<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Access\RoomInvitation;
use P5ych0\GameLobby\Catalog\LobbyApplication;
use P5ych0\GameLobby\Engine\AuthorizedCommand;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;

final readonly class CommandDispatcher
{
    public function __construct(private LobbyApplication $lobby)
    {
    }

    public function execute(CommandEnvelope $command, AccessContext $actor): array
    {
        (new CommandInput())->validate($command);
        $args = $command->arguments;
        $target = $command->kind->itemTarget() ? new ItemId($command->target) : new RoomId($command->target);
        $result = match ($command->kind) {
            CommandKind::AddItem => $this->lobby->items->add($target, $command->roomRevision, new ItemId($args['itemId']),
                new InstanceId($args['instanceId']), ItemSpec::fromArray($args['spec']), $actor),
            CommandKind::ConfigureItem => $this->lobby->items->configure($target, $command->roomRevision, $command->itemRevision, ItemSpec::fromArray($args['spec']), $actor),
            CommandKind::RemoveItem => $this->lobby->items->remove($target, $command->roomRevision, $command->itemRevision, $actor),
            CommandKind::OpenRoom => $this->lobby->rooms->open($target, $command->roomRevision, $actor),
            CommandKind::PauseRoom => $this->lobby->rooms->pause($target, $command->roomRevision, $actor),
            CommandKind::CloseRoom => $this->lobby->rooms->close($target, $command->roomRevision, $actor),
            CommandKind::ConfigureRoom => $this->lobby->rooms->configure($target, $command->roomRevision, $actor, $this->lobby->policies->parse($args['policy'])),
            CommandKind::Invite => $this->lobby->rooms->invite($target, $command->roomRevision, $actor, new RoomInvitation($args['id'], $args['playerId'], $args['expiresAt'])),
            CommandKind::Revoke => $this->lobby->rooms->revoke($target, $command->roomRevision, $actor, $args['id']),
            CommandKind::Engine => $this->lobby->commands->execute($target, $command->itemRevision,
                new AuthorizedCommand($command->id->value, new InstanceId($args['instanceId']), $actor, $args['action'],
                    $command->engineRevision, $args['arguments'], $command->sessionId)),
        };

        return $result->toArray();
    }
}
