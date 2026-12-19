<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Access;

use DomainException;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Catalog\ItemStatus;
use P5ych0\GameLobby\Catalog\RoomItem;
use P5ych0\GameLobby\Catalog\Visibility;
use P5ych0\GameLobby\Engine\EngineInstance;
use P5ych0\GameLobby\Engine\Participation;
use P5ych0\GameLobby\Engine\SessionAccess;

final readonly class RoomAccess
{
    public function visible(Room $room, AccessContext $actor, int $now): bool
    {
        if ($room->policy->visibility === Visibility::Public || $actor->manages($room->ownerId, $room->id->value)) {
            return true;
        }
        foreach ($room->invitations as $invitation) {
            if ($invitation->allows($actor, $now)) {
                return true;
            }
        }

        return false;
    }

    public function requireView(Room $room, AccessContext $actor, int $now): void
    {
        if (!$this->visible($room, $actor, $now)) {
            throw new DomainException('This room is not accessible.');
        }
    }

    /** A null scope means normal room access. Hidden rooms require a frozen session. */
    public function scope(Room $room, RoomItem $item, AccessContext $actor, int $now, EngineInstance $instance): ?Participation
    {
        if ($this->visible($room, $actor, $now)) {
            return null;
        }
        if ($actor->profileActive && $instance instanceof SessionAccess
            && in_array($item->status, [ItemStatus::Active, ItemStatus::Draining], true)) {
            $participation = $instance->participation($actor);
            $suspended = $room->suspended[$actor->playerId][$item->id->value] ?? null;
            if ($participation !== null && $participation->sessionId !== $suspended) {
                return $participation;
            }
        }

        throw new DomainException('This room is not accessible.');
    }

    public function requireManager(Room $room, AccessContext $actor): void
    {
        if (!$actor->profileActive || !$actor->manages($room->ownerId, $room->id->value)) {
            throw new DomainException('Room management requires explicit authority.');
        }
    }
}
