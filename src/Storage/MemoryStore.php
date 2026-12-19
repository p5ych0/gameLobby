<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Storage;

use P5ych0\GameLobby\Access\RoomAudience;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use DomainException;
use P5ych0\GameLobby\Catalog\ItemStatus;
use P5ych0\GameLobby\Support\ScalarData;

final class MemoryStore implements CatalogStore, MemoryParticipant
{
    private array $records = [];

    public function __construct(private readonly MemoryTransaction $unit = new MemoryTransaction())
    {
        $unit->enlist($this);
    }

    public function transaction(): MemoryTransaction
    {
        return $this->unit;
    }

    public function lock(RecordKind $kind, string $id, bool $shared = false): void
    {
        $this->requireWrite();
    }

    public function read(RecordKind $kind, string $id): ?array
    {
        $this->unit->requireOwner();
        $data = $this->records[$kind->value][$id] ?? null;

        return $data === null ? null : json_decode($data, true, 64, JSON_THROW_ON_ERROR);
    }

    public function scan(RecordKind $kind): array
    {
        $this->unit->requireOwner();

        return array_map(static fn (string $data): array => json_decode($data, true, 64, JSON_THROW_ON_ERROR), $this->records[$kind->value] ?? []);
    }

    public function rooms(?LobbyId $lobby, ?RoomId $after, int $limit, ?RoomAudience $audience = null): array
    {
        $rows = array_filter($this->scan(RecordKind::Room), static fn (array $room): bool =>
            ($lobby === null || $room['lobby'] === $lobby->value) && ($after === null || strcmp($room['id'], $after->value) > 0));
        ksort($rows, SORT_STRING);

        return array_slice($rows, 0, $limit, true);
    }

    public function roomsById(array $ids): array
    {
        $rooms = [];
        foreach ($ids as $id) {
            $rooms[$id] = $this->read(RecordKind::Room, (string) $id) ?? throw new DomainException('Unknown room.');
        }

        return $rooms;
    }

    public function items(ItemFilter $filter, ?ItemId $after, ?int $limit, ?RoomAudience $audience = null): array
    {
        $rows = array_filter($this->scan(RecordKind::Item), static fn (array $item): bool =>
            ($filter->room === null || $item['room'] === $filter->room->value)
            && ($filter->engine === null || $item['engine'] === $filter->engine)
            && ($filter->profile === null || $item['terms']['spec']['profile'] === $filter->profile)
            && ($limit === null || $item['status'] !== ItemStatus::Removed->value)
            && ($after === null || strcmp($item['id'], $after->value) > 0));
        ksort($rows, SORT_STRING);

        return array_slice($rows, 0, $limit, true);
    }

    public function itemCounts(array $roomIds): array
    {
        $counts = array_fill_keys($roomIds, 0);
        foreach ($this->scan(RecordKind::Item) as $row) {
            if (isset($counts[$row['room']]) && $row['status'] !== ItemStatus::Removed->value) {
                ++$counts[$row['room']];
            }
        }

        return $counts;
    }

    public function insert(RecordKind $kind, string $id, array $data): void
    {
        $this->requireWrite();
        if ($this->read($kind, $id) !== null) {
            throw new DomainException('Duplicate catalogue identity.');
        }
        $this->records[$kind->value][$id] = json_encode(ScalarData::copy($data), JSON_THROW_ON_ERROR);
    }

    public function replace(RecordKind $kind, string $id, int $expectedRevision, array $data): void
    {
        $this->requireWrite();
        if ($kind === RecordKind::Placement || ($this->read($kind, $id)['revision'] ?? null) !== $expectedRevision
            || ($data['revision'] ?? null) !== $expectedRevision + 1) {
            throw new DomainException('Stale revision or immutable placement.');
        }
        $this->records[$kind->value][$id] = json_encode(ScalarData::copy($data), JSON_THROW_ON_ERROR);
    }

    private function requireWrite(): void
    {
        $this->unit->requireOwner();
        if (!$this->unit->active()) {
            throw new DomainException('Catalogue writes require a transaction.');
        }
    }

    public function capture(): array
    {
        $this->unit->requireOwner();

        return $this->records;
    }

    public function rollback(array $state): void
    {
        $this->requireWrite();
        $this->records = $state;
    }
}
