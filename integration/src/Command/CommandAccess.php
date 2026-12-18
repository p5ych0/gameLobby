<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Access\RoomAccess;
use P5ych0\GameLobby\Engine\EngineRegistry;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameLobby\Storage\RecordKind;

final readonly class CommandAccess
{
    public function __construct(private CatalogRepository $catalogue, private EngineRegistry $engines, private Clock $clock,
        private RoomOperationLocks $roomLocks)
    {
    }

    public function require(CommandEnvelope $command, AccessContext $actor, bool $replay = false): void
    {
        $item = $command->kind->itemTarget() ? $this->catalogue->item(new ItemId($command->target)) : null;
        $roomId = $item?->roomId ?? new RoomId($command->target);
        $this->catalogue->store->lock(RecordKind::Room, $roomId->value, $command->kind === CommandKind::Engine);
        $room = $this->catalogue->room($roomId);
        if ($command->kind !== CommandKind::Engine) {
            (new RoomAccess())->requireManager($room, $actor);
        } else {
            (new RoomAccess())->requireView($room, $actor, $this->clock->now());
        }
        if (in_array($command->kind, [CommandKind::ConfigureRoom, CommandKind::CloseRoom], true)) {
            $this->roomLocks->acquire($roomId);
        }
        if ($item !== null) {
            $this->catalogue->store->lock(RecordKind::Item, $item->id->value);
            $current = $this->catalogue->item($item->id);
            $provider = $this->engines->get($current->terms->spec->engineId);
            $action = $command->arguments['action'] ?? null;
            if ($provider instanceof ResponseAuthorizer) {
                $provider->authorizeResponse($current->instanceId, $actor, $action, $replay);
            } else {
                $provider->restore($current->instanceId)->summary($actor);
            }
        }
    }

    public function requireExecution(CommandEnvelope $command): void
    {
        if ($command->kind !== CommandKind::Engine || ($command->arguments['action'] ?? null) !== 'start') {
            return;
        }
        $item = $this->catalogue->item(new ItemId($command->target));
        $provider = $this->engines->get($item->terms->spec->engineId);
        if ($provider instanceof StartAuthorizer) {
            $provider->authorizeStart($item->instanceId, $this->catalogue->room($item->roomId));
        }
    }
}
