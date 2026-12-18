<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use P5ych0\GamePlayer\Storage\PlayerStore;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Support\ScalarData;

final readonly class PgPlayerStore implements PlayerStore
{
    private Sql $sql;

    public function __construct(private PgUnit $unit, private PlayerMetadata $metadata = new PlayerMetadata())
    {
        $this->sql = new Sql($unit);
    }

    public function transaction(): PgUnit
    {
        return $this->unit;
    }

    public function lock(RecordKind $kind, array $keys): void
    {
        sort($keys, SORT_STRING);
        foreach (array_unique($keys) as $key) {
            $this->unit->lock('player-'.$kind->value, $key);
        }
    }

    public function read(RecordKind $kind, string $key): ?array
    {
        $row = $this->sql->one('SELECT document FROM player_records WHERE kind = ? AND id = ?', [$kind->value, $key]);

        return $row === null ? null : json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR);
    }

    public function insert(RecordKind $kind, string $key, array $data): void
    {
        $this->unit->requireWrite();
        $this->sql->execute('INSERT INTO player_records (kind, id, document, engine_id, instance_id,
            player_id, participation_id, seat_id, role, state, match_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$kind->value, $key, json_encode(ScalarData::copy($data), JSON_THROW_ON_ERROR), ...$this->metadata->fields($kind, $data)]);
    }

    public function replace(RecordKind $kind, string $key, array $data): void
    {
        $this->unit->requireWrite();
        if (in_array($kind, [RecordKind::Journal, RecordKind::Settlement, RecordKind::Unique, RecordKind::Reconciliation, RecordKind::OperationLog], true)) {
            throw new DomainException('Immutable journal, result and receipt records cannot be overwritten.');
        }
        $old = $this->read($kind, $key);
        $statement = $this->sql->execute('UPDATE player_records SET document = ?, engine_id = ?, instance_id = ?, player_id = ?,
            participation_id = ?, seat_id = ?, role = ?, state = ?, match_id = ? WHERE kind = ? AND id = ?',
            [json_encode(ScalarData::copy($data), JSON_THROW_ON_ERROR), ...$this->metadata->fields($kind, $data), $kind->value, $key]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException('Unknown player record.');
        }
        if ($kind === RecordKind::Account && $old['reserved_play'] > $data['reserved_play'] && $data['available'] > $old['available']) {
            $this->unit->faults->hit('after-first-payout');
        }
    }

    public function scan(RecordKind $kind): array
    {
        $records = [];
        foreach ($this->sql->rows('SELECT id, document FROM player_records WHERE kind = ? ORDER BY id', [$kind->value]) as $row) {
            $records[$row['id']] = json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR);
        }

        return $records;
    }

    public function nextSequence(): int
    {
        $this->unit->requireWrite();

        return (int) $this->sql->execute("SELECT nextval('history_sequence')")->fetchColumn();
    }
}
