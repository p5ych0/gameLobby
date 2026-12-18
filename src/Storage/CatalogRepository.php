<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Storage;

use DomainException;
use P5ych0\GameLobby\Catalog\Lobby;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Catalog\RoomItem;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;

final readonly class CatalogRepository
{
    public function __construct(public CatalogStore $store)
    {
    }

    public function lobby(LobbyId $id): Lobby
    {
        return Lobby::fromArray($this->store->read(RecordKind::Lobby, $id->value) ?? throw new DomainException('Unknown lobby.'));
    }

    public function room(RoomId $id): Room
    {
        return Room::fromArray($this->store->read(RecordKind::Room, $id->value) ?? throw new DomainException('Unknown room.'));
    }

    public function item(ItemId $id): RoomItem
    {
        return RoomItem::fromArray($this->store->read(RecordKind::Item, $id->value) ?? throw new DomainException('Unknown item.'));
    }

    public function rooms(?LobbyId $lobby = null): array
    {
        $rooms = array_map(Room::fromArray(...), $this->store->scan(RecordKind::Room));

        return array_values(array_filter($rooms, static fn (Room $room): bool => $lobby === null || $room->lobbyId->value === $lobby->value));
    }

    public function items(?RoomId $room = null): array
    {
        $items = array_map(RoomItem::fromArray(...), $this->store->scan(RecordKind::Item));

        return array_values(array_filter($items, static fn (RoomItem $item): bool => $room === null || $item->roomId->value === $room->value));
    }

    public function saveRoom(Room $room, int $expected): void
    {
        $this->store->replace(RecordKind::Room, $room->id->value, $expected, $room->toArray());
    }

    public function saveItem(RoomItem $item, int $expected): void
    {
        $this->store->replace(RecordKind::Item, $item->id->value, $expected, $item->toArray());
    }
}
