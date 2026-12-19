<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\Room;

/** Optional engine capability for play that outlives room admission. */
interface SessionAccess
{
    public function participation(AccessContext $actor): ?Participation;

    /** Recheck independent access, disconnect if necessary and return the affected session. */
    public function suspend(Room $room, string $playerId): ?string;
}
