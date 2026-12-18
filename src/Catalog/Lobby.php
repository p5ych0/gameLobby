<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use P5ych0\GameLobby\Identity\LobbyId;

final readonly class Lobby
{
    public function __construct(public LobbyId $id, public string $ownerId, public string $name)
    {
    }

    public function toArray(): array
    {
        return ['id' => $this->id->value, 'owner' => $this->ownerId, 'name' => $this->name, 'revision' => 0];
    }

    public static function fromArray(array $data): self
    {
        return new self(new LobbyId($data['id']), $data['owner'], $data['name']);
    }
}
