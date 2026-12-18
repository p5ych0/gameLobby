<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests\Support;

use DomainException;
use P5ych0\GameLobby\Storage\MemoryParticipant;
use P5ych0\GameLobby\Storage\MemoryTransaction;

final class EngineRecords implements MemoryParticipant
{
    private array $records = [];

    public function __construct(public readonly MemoryTransaction $unit)
    {
        $unit->enlist($this);
    }

    public function create(string $id, array $data): void
    {
        if (isset($this->records[$id])) {
            throw new DomainException('Duplicate engine instance.');
        }
        $this->save($id, $data);
    }

    public function read(string $id): array
    {
        $this->unit->requireOwner();
        $data = $this->records[$id] ?? throw new DomainException('Unknown engine instance.');

        return json_decode($data, true, 64, JSON_THROW_ON_ERROR);
    }

    public function save(string $id, array $data): void
    {
        $this->unit->requireOwner();
        if (!$this->unit->active()) {
            throw new DomainException('Engine writes require a transaction.');
        }
        $this->records[$id] = json_encode($data, JSON_THROW_ON_ERROR);
    }

    public function capture(): array
    {
        $this->unit->requireOwner();

        return $this->records;
    }

    public function rollback(array $state): void
    {
        $this->records = $state;
    }
}
