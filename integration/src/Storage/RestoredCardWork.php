<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use Composer\InstalledVersions;
use DomainException;
use InvalidArgumentException;
use P5ych0\CardGames\Runtime\TableRegistryFactory;
use P5ych0\CardGames\Table\TableCodec;
use P5ych0\CardGames\Table\TableRules;
use P5ych0\CardGames\Table\TableStatus;
use P5ych0\GameLobby\Catalog\ItemStatus;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Catalog\RoomItem;
use P5ych0\GameLobby\Catalog\RoomStatus;
use TypeError;
use ValueError;

/** Both card workers must be able to resolve the same engine placement as the catalogue. */
final readonly class RestoredCardWork
{
    public const string COLUMNS = <<<'SQL'
        t.id, t.owner_id, t.status, t.match_id, i.id AS item, i.room_id AS room, p.id AS placement, p.document AS binding,
        i.revision AS item_revision, r.revision AS room_revision,
        CASE WHEN t.document IS JSON OBJECT WITH UNIQUE KEYS THEN t.document END AS document,
        CASE WHEN i.document IS JSON OBJECT WITH UNIQUE KEYS THEN i.document END AS item_document,
        CASE WHEN r.document IS JSON OBJECT WITH UNIQUE KEYS THEN r.document END AS room_document
        SQL;

    public const string PLACEMENT = <<<'SQL'
        LEFT JOIN catalog_records i ON i.kind = 'item' AND i.engine_id = 'cards' AND i.instance_id = t.id
        LEFT JOIN catalog_records r ON r.kind = 'room' AND r.id = i.room_id
        LEFT JOIN catalog_records p ON p.kind = 'placement'
            AND CASE WHEN p.document IS JSON OBJECT WITH UNIQUE KEYS THEN p.document::json->>'item' END = i.id
        SQL;

    // Allow one tick of the scheduler's whole-second clock. Absolute deadlines do not move.
    private const int CLOCK_SKEW_SECONDS = 1;
    public const string INVALID = 'Invalid restored card table placement.';

    public static function registries(): TableRegistryFactory
    {
        return require InstalledVersions::getInstallPath('p5ych0/cardgames') . '/config/tables.php';
    }

    public static function tableCodec(): TableCodec
    {
        return new TableCodec(new TableRules(self::registries()));
    }

    public static function validScores(mixed $data): bool
    {
        if (!is_array($data['scores'] ?? null)) {
            return false;
        }
        foreach ($data['scores'] as $score) {
            if (!is_array($score['components'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    public static function placement(array $row, array $table): string
    {
        [, $room] = self::resolve($row, $table);

        return $room->lobbyId->value;
    }

    /** @return array{RoomItem, Room} */
    public static function resolve(array $row, array $table): array
    {
        $item = json_decode($row['item_document'] ?? '', true, 64);
        $room = json_decode($row['room_document'] ?? '', true, 64);
        if ($row['item'] === null || $row['room'] === null || $row['placement'] !== RoomItem::placementKey('cards', $row['id'])
            || json_decode($row['binding'] ?? '', true, 64) !== ['item' => $row['item']]
            || ($item['id'] ?? null) !== $row['item'] || ($item['room'] ?? null) !== $row['room']
            || ($item['instance'] ?? null) !== $row['id'] || ($item['engine'] ?? null) !== 'cards'
            || ($item['terms']['spec']['engine'] ?? null) !== 'cards' || ($item['terms']['owner'] ?? null) !== $row['owner_id']
            || !is_string($table['config']['profile'] ?? null) || ($item['terms']['spec']['profile'] ?? null) !== $table['config']['profile']
            || ($item['revision'] ?? null) !== $row['item_revision'] || ($room['revision'] ?? null) !== $row['room_revision']
            || ($room['id'] ?? null) !== $row['room'] || ($room['owner'] ?? null) !== $row['owner_id']
            || !isset($room['lobby'], $room['status'], $room['name'], $room['policy'], $room['suspended'], $room['invitations'])
            || !isset($item['status'], $item['accepting'], $item['terms']['spec']['fields'], $item['terms']['required'])
            || !array_key_exists('pending', $item)) {
            throw new DomainException(self::INVALID);
        }
        try {
            self::checkKeys($room['policy'], $room['invitations']);
            $pending = $item['pending'];
            if ($pending !== null && (($pending['spec']['engine'] ?? null) !== 'cards'
                || ($pending['spec']['profile'] ?? null) !== $table['config']['profile']
                || ($pending['owner'] ?? null) !== $row['owner_id'] || !isset($pending['spec']['fields'], $pending['required']))) {
                throw new DomainException(self::INVALID);
            }
            $placement = RoomItem::fromArray($item);
            $parent = Room::fromArray($room);
            self::lifecycle($placement, $parent, $table);
        } catch (DomainException|InvalidArgumentException|TypeError|ValueError $error) {
            throw new DomainException(self::INVALID, previous: $error);
        }

        return [$placement, $parent];
    }

    private static function lifecycle(RoomItem $item, Room $room, array $table): void
    {
        $closed = $table['status'] === TableStatus::Closed->value;
        $busy = isset($table['match']);
        $closing = $item->status === ItemStatus::Draining;
        if ($item->status === ItemStatus::Reserved || ($item->status === ItemStatus::Removed) !== $closed
            || ($table['draining'] ?? null) !== ($closing || $closed) || ($closing && !$busy)
            || ($room->status === RoomStatus::Closed && !$closing && !$closed)
            || ($busy && $item->status === ItemStatus::Suspended)
            || (!$busy && $item->status === ItemStatus::Active && !$item->accepting)
            || ($item->accepting && $item->status !== ItemStatus::Active)
            || ($item->pending !== null && (!$busy || $item->accepting || $item->status !== ItemStatus::Active))) {
            throw new DomainException(self::INVALID);
        }
    }

    /** Guard the catalogue codecs' required array offsets before reusing their typed constructors. */
    private static function checkKeys(array $policy, array $invitations): void
    {
        foreach ($invitations as $invitation) {
            if (!isset($invitation['id'], $invitation['recipient'], $invitation['expiresAt'], $invitation['revoked'])) {
                throw new DomainException(self::INVALID);
            }
        }
        if (!isset($policy['id'], $policy['visibility'], $policy['quota']['min'], $policy['quota']['max'], $policy['required'])
            || !is_array($policy['engines'] ?? null)) {
            throw new DomainException(self::INVALID);
        }
        foreach ($policy['engines'] as $engine) {
            if (!isset($engine['quota']['min'], $engine['quota']['max'], $engine['common']) || !is_array($engine['profiles'] ?? null)) {
                throw new DomainException(self::INVALID);
            }
            foreach ([$engine['common'], ...array_values($engine['profiles'])] as $profile) {
                if (!isset($profile['required']) || !is_array($profile['constraints'] ?? null)) {
                    throw new DomainException(self::INVALID);
                }
                foreach ($profile['constraints'] as $domain) {
                    if (!is_array($domain) || array_diff(['type', 'unit', 'min', 'max', 'values'], array_keys($domain))) {
                        throw new DomainException(self::INVALID);
                    }
                }
            }
        }
    }

    public static function timely(array $row, int $now, int $ordinary): bool
    {
        if ($row['failures'] < 0 || $row['ready_at'] < 0) {
            return false;
        }
        if ($row['lease'] !== null) {
            return preg_match('/\A[0-9a-f]{32}\z/', $row['lease']) === 1
                && $row['ready_at'] <= $now + WorkSchedule::LEASE_SECONDS + self::CLOCK_SKEW_SECONDS;
        }
        if ($row['failures'] > 0) {
            return $row['ready_at'] <= $now + WorkSchedule::retryDelay($row['failures']) + self::CLOCK_SKEW_SECONDS;
        }

        return $row['ready_at'] <= $ordinary + self::CLOCK_SKEW_SECONDS
            && ($row['deadline'] === null || $row['ready_at'] <= $row['deadline']);
    }
}
