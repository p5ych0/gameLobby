<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Storage;

use Closure;
use DomainException;
use P5ych0\GameLobby\Access\RoomAudience;
use P5ych0\GameLobby\Catalog\ItemFilter;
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

    public function projectItem(ItemId $id, Closure $projection): mixed
    {
        if ($this->store instanceof PlacementReader) {
            return $this->store->projectItem($id, $projection);
        }
        $item = $this->item($id);

        return $projection($item, $this->room($item->roomId));
    }

    public function rooms(?LobbyId $lobby, ?RoomId $after, int $limit, ?RoomAudience $audience = null): array
    {
        return array_values(array_map(Room::fromArray(...), $this->store->rooms($lobby, $after, $limit, $audience)));
    }

    public function roomsFor(array $items): array
    {
        $ids = array_map(static fn (RoomItem $item): string => $item->roomId->value, $items);

        $rooms = [];
        foreach ($this->store->roomsById(array_values(array_unique($ids))) as $id => $document) {
            $rooms[$id] = Room::fromArray($document);
        }

        return $rooms;
    }

    public function items(?RoomId $room = null): array
    {
        return array_values(array_map(RoomItem::fromArray(...), $this->store->items(new ItemFilter($room), null, null)));
    }

    public function candidates(ItemFilter $filter, ?ItemId $after, int $limit, RoomAudience $audience): array
    {
        return array_values(array_map(RoomItem::fromArray(...), $this->store->items($filter, $after, $limit, $audience)));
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
