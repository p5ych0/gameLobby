<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use P5ych0\CardGames\Table\HouseAccount;
use P5ych0\GameIntegration\Cards\CardView;
use P5ych0\GameLobby\Engine\ItemView;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Policy\Domain;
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

    public function listings(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $keys = array_map(static fn (InstanceId $id): string => $id->value, $ids);
        $views = [];
        foreach ($this->sql->rows("SELECT t.id, t.revision, t.status, t.listing,
            (t.status <> 'waiting' OR t.listing #>> '{data,start_policy}' <> 'owner'
                OR p.document::json->>'status' = 'active') AS starter_available
            FROM game_tables t LEFT JOIN player_records p ON p.kind = 'profile' AND p.id = t.owner_id WHERE t.id IN ($marks)", $keys) as $row) {
            $data = json_decode($row['listing'], true, 16, JSON_THROW_ON_ERROR);
            if ($data['id'] !== $row['id'] || $data['revision'] !== (int) $row['revision'] || $data['data']['status'] !== $row['status']) {
                throw new DomainException('Stale public table metadata.');
            }
            $occupied = $data['data']['occupied'] ?? null;
            if (!is_int($occupied) || $occupied < 0) {
                throw new DomainException('Invalid public seat count.');
            }
            $views[$row['id']] = new ItemView(new InstanceId($row['id']), $data['revision'], $data['busy'], $data['accepting'] && $row['starter_available'],
                $data['freeSeats'], $data['entry'] === null ? null : Domain::fromArray($data['entry']),
                ['status' => $row['status'], 'occupied' => $occupied], $row['status'] === 'closed');
        }
        if (count($views) !== count($keys)) {
            throw new DomainException('Unknown table in listing.');
        }

        return $views;
    }

    public function find(string $id): Table
    {
        if ($this->unit->writing()) {
            $this->unit->lock('table', $id);
            $query = 'SELECT revision AS table_revision, document FROM game_tables WHERE id = ?';
        } else {
            // Even under READ COMMITTED the exact checkpoint must belong to this table revision.
            $query = 'SELECT t.revision AS table_revision, t.document, s.id, s.table_id, s.match_id, s.revision, s.checkpoint
                FROM game_tables t LEFT JOIN game_sessions s ON s.id = t.session_id WHERE t.id = ?';
        }
        $row = $this->sql->one($query, [$id]) ?? throw new DomainException('Unknown table.');
        $data = json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR);
        if ($data['revision'] !== (int) $row['table_revision']) {
            throw new DomainException('Table revision and private checkpoint disagree.');
        }

        return $this->codec->decode($this->sessions->restore($data, $row));
    }

    public static function bankId(Table $table): ?string
    {
        return $table->config()->profile === 'blackjack' ? HouseAccount::forOwner($table->ownerId) : null;
    }

    public function insert(Table $table): void
    {
        $this->unit->requireWrite();
        $this->unit->lock('table', $table->id);
        $data = $table->toArray();
        $bank = self::bankId($table);
        (new PgPlayerStore($this->unit))->requireActiveOwner($table->ownerId, $bank);
        $this->sql->execute('INSERT INTO game_tables (id, owner_id, bank_id, revision, status, match_id, session_id, listing, document)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [$table->id, $table->ownerId, $bank, ...$this->fields($data, $table)]);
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
        $statement = $this->sql->execute('UPDATE game_tables SET revision = ?, status = ?, match_id = ?, session_id = ?, listing = ?, document = ?
            WHERE id = ? AND revision = ?', [...$this->fields($data, $table), $table->id, $expectedRevision]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException('Stale table revision.');
        }
        $this->sessions->save($data);
        $this->seats->save($table);
    }

    private function fields(array $data, Table $table): array
    {
        $matchId = $data['match']['context']['match_id'] ?? null;
        $sessionId = $data['match']['context']['session_id'] ?? null;
        if ($data['match'] !== null) {
            unset($data['match']['session']);
        }

        $listing = (new CardView())->listing($table)->toArray();

        return [$data['revision'], $data['status'], $matchId, $sessionId,
            json_encode($listing, JSON_THROW_ON_ERROR), json_encode($data, JSON_THROW_ON_ERROR)];
    }
}
