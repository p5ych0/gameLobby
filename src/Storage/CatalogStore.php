<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Storage;

/** A database adapter must make locks, CAS and unique placement effective across processes. */
interface CatalogStore
{
    public function transaction(): Transaction;

    public function lock(RecordKind $kind, string $id, bool $shared = false): void;

    public function read(RecordKind $kind, string $id): ?array;

    public function scan(RecordKind $kind): array;

    public function insert(RecordKind $kind, string $id, array $data): void;

    public function replace(RecordKind $kind, string $id, int $expectedRevision, array $data): void;
}
