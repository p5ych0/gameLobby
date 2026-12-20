<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use InvalidArgumentException;
use OverflowException;
use P5ych0\CardGames\Table\TableRules;
use P5ych0\CardGames\Table\TableStatus;
use P5ych0\GameIntegration\Cards\CardConfiguration;
use P5ych0\GameIntegration\Cards\CardSchema;
use P5ych0\GameLobby\Catalog\ItemStatus;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Catalog\RoomItem;
use P5ych0\GameLobby\Catalog\RoomStatus;
use P5ych0\GameLobby\Engine\EngineDescriptor;
use P5ych0\GameLobby\Policy\RuleRegistry;
use P5ych0\GameLobby\Policy\SpecValidator;
use TypeError;
use ValueError;

/** Include empty placements that have neither a settlement nor a maintenance deadline. */
final readonly class RestoredCatalogAudit
{
    private const string CATALOG = <<<'SQL'
        DECLARE restored_catalog NO SCROLL CURSOR FOR
        SELECT %s, p.revision AS binding_revision,
            CASE WHEN l.document IS JSON OBJECT WITH UNIQUE KEYS THEN l.document END AS lobby,
            CASE WHEN o.document IS JSON OBJECT WITH UNIQUE KEYS THEN o.document END AS owner_document,
            h.claims AS owner_claims
        FROM game_tables t
        FULL JOIN (SELECT * FROM catalog_records WHERE kind = 'item') i
            ON i.engine_id = 'cards' AND i.instance_id = t.id
        FULL JOIN (SELECT * FROM catalog_records WHERE kind = 'placement') p
            ON CASE WHEN p.document IS JSON OBJECT WITH UNIQUE KEYS THEN p.document::json->>'item' END = i.id
        LEFT JOIN catalog_records r ON r.kind = 'room' AND r.id = i.room_id
        LEFT JOIN catalog_records l ON l.kind = 'lobby' AND l.id = r.document::json->>'lobby'
        LEFT JOIN player_records o ON o.kind = 'profile' AND o.id = t.owner_id
        LEFT JOIN host_claims h ON h.player_id = t.owner_id
        WHERE t.id IS NOT NULL OR i.id IS NULL OR i.engine_id = 'cards'
            OR i.document::json->>'engine' = 'cards' OR i.document::json #>> '{terms,spec,engine}' = 'cards'
        SQL;

    private CardConfiguration $configuration;
    private EngineDescriptor $engine;
    private SpecValidator $validator;

    public function __construct(private PgUnit $unit)
    {
        $registries = RestoredCardWork::registries();
        $schema = new CardSchema($registries);
        $this->engine = $schema->describe();
        $this->configuration = new CardConfiguration($schema, new TableRules($registries));
        $this->validator = new SpecValidator(RuleRegistry::standard());
    }

    public function verify(): void
    {
        $this->unit->readSnapshot(function (): void {
            $sql = new Sql($this->unit);
            $sql->execute(sprintf(self::CATALOG, RestoredCardWork::COLUMNS));
            while (($rows = $sql->rows('FETCH FORWARD 32 FROM restored_catalog')) !== []) {
                $standalone = $terms = [];
                foreach ($rows as $row) {
                    if ($row['id'] === null) {
                        throw new DomainException(RestoredCardWork::INVALID);
                    }
                    if ($row['item'] === null) {
                        $standalone[] = RoomItem::placementKey('cards', $row['id']);
                        continue;
                    }
                    $this->hosted($row, $terms);
                }
                $this->standalone($sql, $standalone);
            }
            $this->receipts($sql);
        });
    }

    private function hosted(array $row, array &$terms): void
    {
        $table = json_decode($row['document'] ?? '', true, 64);
        $lobby = json_decode($row['lobby'] ?? '', true, 64);
        if (($table['id'] ?? null) !== $row['id'] || ($table['status'] ?? null) !== $row['status']
            || ($table['owner_id'] ?? null) !== $row['owner_id'] || $row['binding_revision'] !== 0) {
            throw new DomainException(RestoredCardWork::INVALID);
        }
        [$item, $room] = RestoredCardWork::resolve($row, $table);
        if (($lobby['id'] ?? null) !== $room->lobbyId->value || ($lobby['owner'] ?? null) !== $room->ownerId
            || !is_string($lobby['name'] ?? null)) {
            throw new DomainException(RestoredCardWork::INVALID);
        }
        $retired = $room->status === RoomStatus::Closed && $row['status'] === TableStatus::Closed->value;
        RestoredOwner::verify($row['owner_id'], $row['owner_document'], $row['owner_claims'], $retired);
        $this->policy($item, $room);
        // Frozen terms can differ from the next policy. Rebuild only the current table, once per distinct spec in this batch.
        $key = json_encode([$item->terms->spec->toArray(), $item->terms->requirements], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $terms[$key] ??= $this->configuration($item);
        if (!RestoredFields::match($terms[$key], $table['config'])) {
            throw new DomainException(RestoredCardWork::INVALID);
        }
    }

    private function policy(RoomItem $item, Room $room): void
    {
        if ($item->revision < 1 || ($item->status !== ItemStatus::Removed && ($room->policy->engines['cards']->quota->maximum ?? 0) < 1)) {
            throw new DomainException(RestoredCardWork::INVALID);
        }
        if (!$item->accepting && $item->pending === null) {
            return;
        }
        $next = $item->pending ?? $item->terms;
        try {
            $expected = $this->validator->validate($this->engine, $next->spec, $room->policy)->withOwner($room->ownerId);
            if (!RestoredFields::match($expected->toArray(), $next->toArray())
                || ($item->pending !== null && $this->configuration->table($next)->allowedPlayers !== $next->spec->fields['players'])) {
                throw new DomainException(RestoredCardWork::INVALID);
            }
        } catch (DomainException|InvalidArgumentException|OverflowException|TypeError|ValueError $error) {
            throw new DomainException(RestoredCardWork::INVALID, previous: $error);
        }
    }

    private function configuration(RoomItem $item): array
    {
        $spec = $item->terms->spec;
        try {
            $definitions = $this->engine->profile($spec->profileId)->fields;
            if (array_diff_key($spec->fields, $definitions) !== []) {
                throw new DomainException(RestoredCardWork::INVALID);
            }
            foreach ($definitions as $key => $field) {
                if ($field->required || array_key_exists($key, $spec->fields)) {
                    $field->validate($spec->fields[$key] ?? null, $field->domain, $key);
                }
            }

            return $this->configuration->table($item->terms)->toArray();
        } catch (DomainException|InvalidArgumentException|OverflowException|TypeError|ValueError $error) {
            throw new DomainException(RestoredCardWork::INVALID, previous: $error);
        }
    }

    /** A raw PgTableStore insert needs no catalogue. A surviving card binding rules out that case. */
    private function standalone(Sql $sql, array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $markers = implode(',', array_fill(0, count($keys), '?'));
        if ($sql->one("SELECT 1 FROM catalog_records WHERE kind = 'placement' AND id IN ($markers) LIMIT 1", $keys) !== null) {
            throw new DomainException(RestoredCardWork::INVALID);
        }
    }

    /** An item receipt proves immutable placement even if all three rows have disappeared. */
    private function receipts(Sql $sql): void
    {
        $missing = $sql->one(<<<'SQL'
            SELECT 1 FROM (
                SELECT CASE WHEN response IS JSON OBJECT THEN response::json END AS data FROM command_receipts
                WHERE response LIKE '%"spec"%'
            ) c
            WHERE c.data #>> '{spec,engine}' = 'cards' AND NOT EXISTS (
                SELECT 1 FROM catalog_records i WHERE i.kind = 'item' AND i.engine_id = 'cards'
                    AND i.instance_id = c.data #>> '{engine,id}' AND i.id = c.data->>'id' AND i.room_id = c.data->>'room'
            )
            LIMIT 1
            SQL);
        if ($missing !== null) {
            throw new DomainException(RestoredCardWork::INVALID);
        }
    }
}
