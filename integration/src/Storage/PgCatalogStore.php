<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use P5ych0\GameLobby\Access\RoomAudience;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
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
        return $this->documents('SELECT id, document FROM catalog_records WHERE kind = ? ORDER BY id', [$kind->value]);
    }

    public function rooms(?LobbyId $lobby, ?RoomId $after, int $limit, ?RoomAudience $audience = null): array
    {
        $parameters = [];
        $where = "kind = 'room'";
        if ($audience !== null) {
            $where .= ' AND '.$this->visibility($audience, $parameters);
        }

        return $this->select($where, ["document::json->>'lobby'" => $lobby?->value], $after?->value, $limit, $parameters);
    }

    public function roomsById(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        return $this->documents("SELECT id, document FROM catalog_records WHERE kind = 'room' AND id IN ($placeholders)", $ids);
    }

    public function items(ItemFilter $filter, ?ItemId $after, ?int $limit, ?RoomAudience $audience = null): array
    {
        $where = "kind = 'item'";
        $parameters = [];
        if ($limit !== null) {
            $where .= " AND status <> 'removed'";
            if ($audience !== null) {
                $where .= " AND room_id IN (SELECT id FROM catalog_records WHERE kind = 'room' AND "
                    .$this->visibility($audience, $parameters).')';
            }
            $where .= $this->cardCriteria($filter, $parameters);
        }

        return $this->select($where, ['room_id' => $filter->room?->value, 'engine_id' => $filter->engine,
            'profile_id' => $filter->profile], $after?->value, $limit, $parameters);
    }

    /** The indexed candidate and the exact deadline check must match the same invitation. */
    private function visibility(RoomAudience $audience, array &$parameters): string
    {
        if ($audience->playerId === null) {
            return 'room_public';
        }
        $conditions = ['room_public', 'room_owner = ?'];
        $parameters[] = $audience->playerId;
        if ($audience->managedRooms !== []) {
            $conditions[] = 'id = ANY(ARRAY(SELECT json_array_elements_text(?::json)))';
            $parameters[] = json_encode($audience->managedRooms, JSON_THROW_ON_ERROR);
        }
        $conditions[] = "(invitations @> ?::jsonb AND EXISTS (
            SELECT 1 FROM jsonb_array_elements(invitations) AS invite
            WHERE invite->>'recipient' = ? AND NOT (invite->>'revoked')::boolean
                AND (invite->>'expiresAt')::bigint > ?))";
        $parameters[] = json_encode([['recipient' => $audience->playerId]], JSON_THROW_ON_ERROR);
        $parameters[] = $audience->playerId;
        $parameters[] = $audience->now;

        return '('.implode(' OR ', $conditions).')';
    }

    /** Only CardView guarantees an integer entry interval. Other providers retain their own domain checks. */
    private function cardCriteria(ItemFilter $filter, array &$parameters): string
    {
        if ($filter->engine !== null && $filter->engine !== 'cards') {
            return '';
        }
        $criteria = [];
        if ($filter->available !== null) {
            $criteria[] = ($filter->available ? '' : 'NOT ')."(catalog_records.status = 'active'
                AND catalog_records.accepting AND (t.listing->>'accepting')::boolean
                AND EXISTS (SELECT 1 FROM catalog_records r WHERE r.kind = 'room'
                    AND r.id = catalog_records.room_id AND r.status = 'open'))";
        }
        if ($filter->freeSeats !== null) {
            $criteria[] = "(t.listing->>'freeSeats')::bigint >= ?";
            $parameters[] = $filter->freeSeats;
        }
        if ($filter->entryAmount !== null) {
            $criteria[] = "t.listing #>> '{entry,unit}' = ? AND CAST(? AS bigint) BETWEEN
                (t.listing #>> '{entry,min}')::bigint AND (t.listing #>> '{entry,max}')::bigint";
            $parameters[] = $filter->entryUnit->value;
            $parameters[] = $filter->entryAmount;
        }
        if ($criteria === []) {
            return '';
        }
        // A scalar lookup on the unique table ID preserves ordered, early-stop catalogue reads.
        $match = '(SELECT '.implode(' AND ', $criteria).' FROM game_tables t WHERE t.id = catalog_records.instance_id)';

        return $filter->engine === null ? " AND (engine_id <> 'cards' OR ".$match.')' : ' AND '.$match;
    }

    public function itemCounts(array $roomIds): array
    {
        if ($roomIds === []) {
            return [];
        }
        $counts = array_fill_keys($roomIds, 0);
        $placeholders = implode(',', array_fill(0, count($roomIds), '?'));
        $rows = $this->sql->rows("SELECT room_id, count(*) AS total FROM catalog_records WHERE kind = 'item'
            AND room_id IN ($placeholders) AND status <> 'removed' GROUP BY room_id", $roomIds);
        foreach ($rows as $row) {
            $counts[$row['room_id']] = (int) $row['total'];
        }

        return $counts;
    }

    private function select(string $where, array $filters, ?string $after, ?int $limit, array $parameters = []): array
    {
        foreach ($filters as $field => $value) {
            if ($value !== null) {
                $where .= ' AND '.$field.' = ?';
                $parameters[] = $value;
            }
        }
        if ($after !== null) {
            $where .= ' AND id COLLATE "C" > ?';
            $parameters[] = $after;
        }
        $sql = 'SELECT id, document FROM catalog_records WHERE '.$where.' ORDER BY id COLLATE "C"';
        if ($limit !== null) {
            $sql .= ' LIMIT ?';
            $parameters[] = $limit;
        }

        return $this->documents($sql, $parameters);
    }

    private function documents(string $query, array $parameters): array
    {
        $records = [];
        foreach ($this->sql->rows($query, $parameters) as $row) {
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
