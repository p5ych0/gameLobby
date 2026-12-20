<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Storage;

use Closure;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Catalog\RoomItem;
use P5ych0\GameLobby\Identity\ItemId;

/** Optional consistent read across catalogue and engine data in a shared store. */
interface PlacementReader
{
    /** @param Closure(RoomItem, Room): mixed $projection A side-effect-free read that may be retried. */
    public function projectItem(ItemId $id, Closure $projection): mixed;
}
