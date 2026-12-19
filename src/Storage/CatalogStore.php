<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Storage;

use P5ych0\GameLobby\Access\RoomAudience;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;

/**
 * Database adapters must enforce locks, CAS and unique placement across processes.
 * Audience is a candidate filter for paged discovery. The core rechecks access
 * even when a store, such as MemoryStore, returns a broader set of candidates.
 */
interface CatalogStore
{
    public function transaction(): Transaction;

    public function lock(RecordKind $kind, string $id, bool $shared = false): void;

    public function read(RecordKind $kind, string $id): ?array;

    public function scan(RecordKind $kind): array;

    public function rooms(?LobbyId $lobby, ?RoomId $after, int $limit, ?RoomAudience $audience = null): array;

    /** @return iterable<int|string, array> Keyed by room ID. */
    public function roomsById(array $ids): iterable;

    public function items(ItemFilter $filter, ?ItemId $after, ?int $limit, ?RoomAudience $audience = null): array;

    /** @param list<string> $roomIds @return array<int|string, int> Includes zero for empty rooms. */
    public function itemCounts(array $roomIds): array;

    public function insert(RecordKind $kind, string $id, array $data): void;

    public function replace(RecordKind $kind, string $id, int $expectedRevision, array $data): void;
}
