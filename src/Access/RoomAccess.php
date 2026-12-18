<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Access;

use DomainException;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Catalog\Visibility;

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

    public function requireManager(Room $room, AccessContext $actor): void
    {
        if (!$actor->manages($room->ownerId, $room->id->value)) {
            throw new DomainException('Room management requires explicit authority.');
        }
    }
}
