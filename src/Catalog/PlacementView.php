<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Engine\ItemView;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;

final readonly class PlacementView
{
    public function __construct(public ItemId $id, public RoomId $roomId, public int $revision, public ItemStatus $status,
        public bool $accepting, public ItemSpec $spec, public ItemView $engine)
    {
    }

    public function toArray(): array
    {
        return ['id' => $this->id->value, 'room' => $this->roomId->value, 'revision' => $this->revision,
            'status' => $this->status->value, 'accepting' => $this->accepting, 'spec' => $this->spec->toArray(), 'engine' => $this->engine->toArray()];
    }
}
