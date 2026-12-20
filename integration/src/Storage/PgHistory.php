<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use P5ych0\GamePlayer\History\HistoryCursor;
use P5ych0\GamePlayer\History\HistoryPage;
use P5ych0\GamePlayer\History\HistoryPager;
use P5ych0\GamePlayer\History\HistoryProjection;
use P5ych0\GamePlayer\History\HistoryQuery;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Storage\RecordKind;

/** Transactional, owner-specific views. A settlement projects one row per affected player. */
final readonly class PgHistory
{
    private Sql $sql;

    public function __construct(private PgUnit $unit, private HistoryProjection $projection = new HistoryProjection())
    {
        $this->sql = new Sql($unit);
    }

    public function insert(RecordKind $kind, string $key, array $data): void
    {
        $this->unit->requireWrite();
        foreach ($this->projection->rows($kind, $data) as $owner => $row) {
            $this->sql->execute('INSERT INTO player_history
                (kind, id, player_id, occurred_at, sequence_no, event_type, engine_id, match_id, profile, asset_id, document)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [...array_values($this->columns($kind, $key, (string) $owner, $row)), json_encode($row, JSON_THROW_ON_ERROR)]);
        }
    }

    public function columns(RecordKind $kind, string $key, string $owner, array $row): array
    {
        return ['kind' => $kind->value, 'id' => $key, 'player_id' => $owner,
            'occurred_at' => $row['timestamp'], 'sequence_no' => $row['sequence'],
            'event_type' => $this->filterKey($row['type']), 'engine_id' => $this->filterKey($row['engine_id']),
            'match_id' => $this->filterKey($row['match_id']), 'profile' => $this->filterKey($row['profile'] ?? null),
            'asset_id' => $this->filterKey($row['asset_id'])];
    }

    public function complete(string $key, array $data): void
    {
        $this->unit->requireWrite();
        $owner = $data['start']['player_id'];
        $row = $this->projection->rows(RecordKind::Game, $data)[$owner];
        $changed = $this->sql->execute("UPDATE player_history SET event_type = ?, document = ?
            WHERE kind = 'game' AND id = ? AND player_id = ? AND occurred_at = ? AND sequence_no = ?",
            [$this->filterKey($row['type']), json_encode($row, JSON_THROW_ON_ERROR), $key, $owner, $row['timestamp'], $row['sequence']]);
        if ($changed->rowCount() !== 1) {
            throw new DomainException('Completion requires its original game-history row.');
        }
    }

    public function page(RecordKind $kind, PlayerId $player, HistoryQuery $query): HistoryPage
    {
        [$statement, $parameters] = $this->selection($kind, $player, $query);
        $records = $this->sql->rows($statement, $parameters);
        $rows = array_map(static fn (array $row): array => json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR), $records);

        return (new HistoryPager())->fromSorted($rows, $query);
    }

    public function selection(RecordKind $kind, PlayerId $player, HistoryQuery $query): array
    {
        $statement = 'SELECT document FROM player_history WHERE kind = ? AND player_id = ? AND occurred_at BETWEEN ? AND ?';
        $parameters = [$kind->value, $player->value, $query->from, $query->until];
        foreach ($query->filters() as $key => $value) {
            if ($value !== null) {
                $column = $key === 'type' ? 'event_type' : $key;
                $statement .= ' AND '.$column.' = ?';
                $parameters[] = $this->filterKey($value);
            }
        }
        $order = $kind === RecordKind::Journal ? 'sequence_no, occurred_at' : 'occurred_at, sequence_no';
        if ($query->after !== null) {
            $statement .= ' AND ('.$order.') > (?, ?)';
            array_push($parameters, ...HistoryCursor::sortKey($kind, $query->after->timestamp, $query->after->sequence));
        }
        $parameters[] = $query->limit + 1;

        return [$statement.' ORDER BY '.$order.' LIMIT ?', $parameters];
    }

    /** Journal correlations are free-form. Bind only strings and keep NUL and oversized values safe for PostgreSQL text indexes. */
    private function filterKey(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        return strlen($value) > 128 ? '#'.hash('sha256', $value) : rawurlencode($value);
    }
}
