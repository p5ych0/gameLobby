<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;

final readonly class RoomView
{
    public function __construct(public RoomId $id, public LobbyId $lobbyId, public string $name, public RoomStatus $status,
        public int $revision, public RoomPolicy $policy, public int $itemCount)
    {
    }

    public function toArray(): array
    {
        return ['id' => $this->id->value, 'lobby' => $this->lobbyId->value, 'name' => $this->name, 'status' => $this->status->value,
            'revision' => $this->revision, 'policy' => $this->policy->toArray(), 'items' => $this->itemCount];
    }
}
