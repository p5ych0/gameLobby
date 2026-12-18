<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Storage;

use DomainException;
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
