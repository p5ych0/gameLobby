<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Access;

/** Only the fields needed to prefilter discovery. RoomAccess still checks each result. */
final readonly class RoomAudience
{
    public ?string $playerId;
    public array $managedRooms;

    public function __construct(AccessContext $actor, public int $now)
    {
        $this->playerId = $actor->playerId;
        $this->managedRooms = $actor->managedRooms();
    }
}
