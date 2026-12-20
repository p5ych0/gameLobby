<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use Closure;
use DomainException;
use P5ych0\GameLobby\Access\RoomAudience;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Catalog\RoomItem;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameLobby\Storage\CatalogStore;
use P5ych0\GameLobby\Storage\PlacementReader;
use P5ych0\GameLobby\Storage\RecordKind;
use P5ych0\GameLobby\Support\ScalarData;
use PDO;

final readonly class PgCatalogStore implements CatalogStore, PlacementReader
{
    // Probe a bounded prefix before choosing the ordered dense-grant query.
    private const int SPARSE_GRANT_LIMIT = 256;
    private const int MAX_READ_ATTEMPTS = 3;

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

    public function projectItem(ItemId $id, Closure $projection): mixed
    {
        $nested = $this->unit->connection()->inTransaction();

        return $this->unit->project(function () use ($id, $projection, $nested): mixed {
            $repository = new CatalogRepository($this);
            for ($attempt = 0; $attempt < self::MAX_READ_ATTEMPTS; ++$attempt) {
                $item = $repository->item($id);
                $room = $repository->room($item->roomId);
                $result = $projection($item, $room);
                if (!$nested || $this->unchanged($item, $room)) {
                    return $result;
                }
            }
            throw new DomainException('The room or item changed repeatedly. Retry the read.');
        });
    }

    /** A READ COMMITTED caller needs one check of both increasing revisions after the last engine read. */
    private function unchanged(RoomItem $item, Room $room): bool
    {
        return $this->sql->one("SELECT 1 FROM catalog_records i
            JOIN catalog_records r ON r.kind = 'room' AND r.id = i.room_id
            WHERE i.kind = 'item' AND i.id = ? AND i.revision = ? AND r.id = ? AND r.revision = ?",
            [$item->id->value, $item->revision, $room->id->value, $room->revision]) !== null;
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

    public function roomsById(array $ids): iterable
    {
        if ($ids === []) {
            return;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        $statement = $this->sql->execute("SELECT id, document FROM catalog_records WHERE kind = 'room' AND id IN ($placeholders)", $ids);
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            yield $row['id'] => json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR);
        }
    }

    public function items(ItemFilter $filter, ?ItemId $after, ?int $limit, ?RoomAudience $audience = null): array
    {
        $where = "kind = 'item'";
        $parameters = [];
        if ($limit !== null) {
            $where .= " AND status <> 'removed'";
            if ($audience !== null) {
                $where .= " AND room_id IN (SELECT id FROM catalog_records WHERE kind = 'room' AND "
                    .$this->visibility($audience, $parameters).($filter->available === true ? " AND status = 'open'" : '').')';
            }
            if ($filter->available !== null) {
                $where .= $this->availability($filter, $audience !== null && $filter->available);
            }
            $where .= $this->cardCriteria($filter, $parameters);
        }

        return $this->select($where, ['room_id' => $filter->room?->value, 'engine_id' => $filter->engine,
            'profile_id' => $filter->profile], $after?->value, $limit, $parameters);
    }

    /** Grant deadlines are computed only from unrevoked invitations to this recipient. */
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
        $many = $this->sql->one('SELECT 1 FROM room_grants WHERE recipient = ? AND expires_at > ? ORDER BY expires_at OFFSET ? LIMIT 1',
            [$audience->playerId, $audience->now, self::SPARSE_GRANT_LIMIT]);
        // Both branches check the complete set of current grants, even if it changed after the probe.
        $conditions[] = $many === null
            ? 'id = ANY(ARRAY(SELECT room_id FROM room_grants WHERE recipient = ? AND expires_at > ?))'
            : 'EXISTS (SELECT 1 FROM room_grants g WHERE g.room_id = catalog_records.id AND g.recipient = ? AND g.expires_at > ? OFFSET 0)';
        $parameters[] = $audience->playerId;
        $parameters[] = $audience->now;

        return '('.implode(' OR ', $conditions).')';
    }

    /** Match placement rules for known public projections. Other engines retain the core filter. */
    private function availability(ItemFilter $filter, bool $openRoomsOnly): string
    {
        $cards = "(SELECT (t.listing->>'accepting')::boolean AND
            (t.status <> 'waiting' OR t.listing #>> '{data,start_policy}' <> 'owner'
                OR (SELECT p.document::json->>'status' = 'active' FROM player_records p
                    WHERE p.kind = 'profile' AND p.id = t.owner_id)) FROM game_tables t
            WHERE t.id = catalog_records.instance_id AND t.id = t.listing->>'id'
            AND t.revision = (t.listing->>'revision')::bigint AND t.status = t.listing #>> '{data,status}')";
        $demo = '(SELECT NOT d.closed AND NOT d.busy FROM demo_engines d
            WHERE d.engine_id = catalog_records.engine_id AND d.id = catalog_records.instance_id
            AND d.source_engine = d.engine_id AND d.source_revision = d.revision)';
        $engine = match ($filter->engine) {
            'cards' => $cards,
            'slot', 'roulette' => $demo,
            null => "CASE engine_id WHEN 'cards' THEN $cards ELSE $demo END",
            default => null,
        };
        if ($engine === null) {
            return '';
        }
        // Scalar lookups preserve early stopping when only a few ordered items are needed.
        $accepting = "status = 'active' AND accepting AND $engine";
        if (!$openRoomsOnly) {
            $accepting .= " AND (SELECT r.status = 'open' FROM catalog_records r
                WHERE r.kind = 'room' AND r.id = catalog_records.room_id)";
        }
        $other = $filter->engine === null ? "engine_id NOT IN ('cards', 'slot', 'roulette') OR " : '';

        // Keep an unknown result in the batch so listing validation reports a missing or stale projection.
        $reject = $filter->available ? 'FALSE' : 'TRUE';

        return " AND ($other($accepting) IS NOT $reject)";
    }

    /** Only CardView guarantees an integer entry interval. Other providers retain their own domain checks. */
    private function cardCriteria(ItemFilter $filter, array &$parameters): string
    {
        if ($filter->engine !== null && $filter->engine !== 'cards') {
            return '';
        }
        $criteria = [];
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
        $match = "(SELECT CASE WHEN t.id = t.listing->>'id'
            AND t.revision = (t.listing->>'revision')::bigint AND t.status = t.listing #>> '{data,status}'
            THEN COALESCE((".implode(' AND ', $criteria)."), FALSE) END
            FROM game_tables t WHERE t.id = catalog_records.instance_id) IS NOT FALSE";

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
        if ($kind === RecordKind::Lobby || $kind === RecordKind::Room) {
            (new PgPlayerStore($this->unit))->requireActiveOwner($data['owner']);
        }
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
