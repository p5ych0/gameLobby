<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use P5ych0\GameLobby\Storage\CatalogStore;
use P5ych0\GameLobby\Storage\RecordKind;
use P5ych0\GameLobby\Support\ScalarData;

final readonly class PgCatalogStore implements CatalogStore
{
    private Sql $sql;

    public function __construct(private PgUnit $unit)
    {
        $this->sql = new Sql($unit);
    }

    public function transaction(): PgUnit
    {
        return $this->unit;
    }

    public function lock(RecordKind $kind, string $id, bool $shared = false): void
    {
        $this->unit->lock('catalog-'.$kind->value, $id, $shared);
    }

    public function read(RecordKind $kind, string $id): ?array
    {
        $row = $this->sql->one('SELECT document FROM catalog_records WHERE kind = ? AND id = ?', [$kind->value, $id]);

        return $row === null ? null : json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR);
    }

    public function scan(RecordKind $kind): array
    {
        $records = [];
        foreach ($this->sql->rows('SELECT id, document FROM catalog_records WHERE kind = ? ORDER BY id', [$kind->value]) as $row) {
            $records[$row['id']] = json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR);
        }

        return $records;
    }

    public function insert(RecordKind $kind, string $id, array $data): void
    {
        $this->unit->requireWrite();
        $this->sql->execute('INSERT INTO catalog_records (kind, id, revision, room_id, engine_id, instance_id, document)
            VALUES (?, ?, ?, ?, ?, ?, ?)', [$kind->value, $id, $data['revision'] ?? 0,
            $data['room'] ?? null, $data['engine'] ?? null, $data['instance'] ?? null, json_encode(ScalarData::copy($data), JSON_THROW_ON_ERROR)]);
    }

    public function replace(RecordKind $kind, string $id, int $expectedRevision, array $data): void
    {
        $this->unit->requireWrite();
        if ($kind === RecordKind::Placement || ($data['revision'] ?? null) !== $expectedRevision + 1) {
            throw new DomainException('Placements are immutable; updated records must advance exactly one revision.');
        }
        $statement = $this->sql->execute('UPDATE catalog_records SET revision = ?, document = ? WHERE kind = ? AND id = ? AND revision = ?',
            [$data['revision'], json_encode(ScalarData::copy($data), JSON_THROW_ON_ERROR), $kind->value, $id, $expectedRevision]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException('Stale catalogue revision.');
        }
    }
}
