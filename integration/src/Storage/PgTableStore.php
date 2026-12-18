<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\TableCodec;
use P5ych0\CardGames\Table\TableStore;

final readonly class PgTableStore implements TableStore
{
    private Sql $sql;
    private SessionRows $sessions;
    private SeatRows $seats;

    public function __construct(private PgUnit $unit, private TableCodec $codec)
    {
        $this->sql = new Sql($unit);
        $this->sessions = new SessionRows($unit);
        $this->seats = new SeatRows($unit);
    }

    public function transaction(): PgUnit
    {
        return $this->unit;
    }

    public function ids(): array
    {
        return array_column($this->sql->rows('SELECT id FROM game_tables ORDER BY id'), 'id');
    }

    public function find(string $id): Table
    {
        if ($this->unit->active()) {
            $this->unit->lock('table', $id);
        }
        $row = $this->sql->one('SELECT revision, document FROM game_tables WHERE id = ?', [$id]) ?? throw new DomainException('Unknown table.');
        $data = json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR);
        if ($data['revision'] !== (int) $row['revision']) {
            throw new DomainException('Table revision and private checkpoint disagree.');
        }

        return $this->codec->decode($this->sessions->restore($data));
    }

    public function insert(Table $table): void
    {
        $this->unit->requireWrite();
        $this->unit->lock('table', $table->id);
        $data = $table->toArray();
        $this->sql->execute('INSERT INTO game_tables (id, revision, status, match_id, session_id, document) VALUES (?, ?, ?, ?, ?, ?)',
            [$table->id, ...$this->fields($data)]);
        $this->sessions->save($data);
        $this->seats->save($table);
    }

    public function save(Table $table, int $expectedRevision): void
    {
        $this->unit->requireWrite();
        $this->unit->lock('table', $table->id);
        if ($table->revision() !== $expectedRevision + 1) {
            throw new DomainException('A table update must advance exactly one revision.');
        }
        $data = $table->toArray();
        $statement = $this->sql->execute('UPDATE game_tables SET revision = ?, status = ?, match_id = ?, session_id = ?, document = ?
            WHERE id = ? AND revision = ?', [...$this->fields($data), $table->id, $expectedRevision]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException('Stale table revision.');
        }
        $this->sessions->save($data);
        $this->seats->save($table);
    }

    private function fields(array $data): array
    {
        $matchId = $data['match']['context']['match_id'] ?? null;
        $sessionId = $data['match']['context']['session_id'] ?? null;
        if ($data['match'] !== null) {
            unset($data['match']['session']);
        }

        return [$data['revision'], $data['status'], $matchId, $sessionId, json_encode($data, JSON_THROW_ON_ERROR)];
    }
}
