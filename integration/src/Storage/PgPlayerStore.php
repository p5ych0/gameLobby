<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use Closure;
use DomainException;
use P5ych0\GamePlayer\History\HistoryPage;
use P5ych0\GamePlayer\History\HistoryQuery;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\ProfileRepository;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\OrderedJournalSource;
use P5ych0\GamePlayer\Storage\PendingTopUpSource;
use P5ych0\GamePlayer\Storage\PlayerStore;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Support\ScalarData;

final readonly class PgPlayerStore implements PlayerStore, PendingTopUpSource, OrderedJournalSource
{
    private Sql $sql;
    private PgHistory $history;

    public function __construct(private PgUnit $unit, private PlayerMetadata $metadata = new PlayerMetadata())
    {
        $this->sql = new Sql($unit);
        $this->history = new PgHistory($unit);
    }

    public function transaction(): PgUnit
    {
        return $this->unit;
    }

    public function readSnapshot(Closure $operation): mixed
    {
        return $this->unit->readSnapshot($operation);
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
        if ($kind === RecordKind::Journal || $kind === RecordKind::Game) {
            $this->history->insert($kind, $key, $data);
        }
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
        if ($kind === RecordKind::Game) {
            $this->history->complete($key, $data);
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

    public function history(RecordKind $kind, PlayerId $player, HistoryQuery $query): HistoryPage
    {
        return $this->history->page($kind, $player, $query);
    }

    /** Serialize object creation with the owner's final status transition, including absent treasury keys. */
    public function requireActiveOwner(string $owner, ?string $bank = null): void
    {
        $this->lock(RecordKind::Profile, $bank === null ? [$owner] : [$owner, $bank]);
        (new ProfileRepository($this))->get(new PlayerId($owner))->requireActive();
        if ($bank !== null && ($this->read(RecordKind::Profile, $bank)['status'] ?? null) === ProfileStatus::Closed->value) {
            throw new DomainException('A closed house account cannot back a new table.');
        }
    }

    public function hasActiveParticipation(PlayerId $player): bool
    {
        return $this->sql->one("SELECT 1 FROM player_records WHERE kind = 'reserve' AND state = 'active' AND player_id = ?
            UNION ALL SELECT 1 FROM player_history WHERE kind = 'game' AND event_type = 'started' AND player_id = ?
            UNION ALL SELECT 1 FROM demo_engines WHERE active_player = ?
            UNION ALL SELECT 1 FROM table_seats WHERE player_id = ?
            UNION ALL SELECT 1 FROM game_tables WHERE owner_id = ? AND status <> 'closed'
            UNION ALL SELECT 1 FROM game_tables WHERE bank_id = ? AND status <> 'closed'
            UNION ALL SELECT 1 FROM catalog_records WHERE kind = 'room' AND room_owner = ? AND status <> 'closed'
            UNION ALL SELECT 1 FROM catalog_records r JOIN catalog_records i ON i.room_id = r.id
                WHERE r.kind = 'room' AND r.room_owner = ? AND i.kind = 'item' AND i.status = 'draining'
            LIMIT 1", array_fill(0, 8, $player->value)) !== null;
    }

    public function hasPendingTransfer(PlayerId $player): bool
    {
        // Match the partial expression index and the same document consumed by the transfer worker.
        return $this->sql->one(<<<'SQL'
            SELECT 1 FROM player_records
            WHERE kind = 'transfer'
              AND (CASE WHEN document IS JSON OBJECT THEN document::json->>'status' END) = 'pending'
              AND document::json #>> '{request,player_id}' = ?
            LIMIT 1
            SQL, [$player->value]) !== null;
    }

    public function pendingTopUpAmounts(): iterable
    {
        // Reconcile from the transfer documents, independently of derived state and outbox columns.
        // Return a NULL marker for unclassifiable records, including malformed JSON.
        $rows = $this->sql->execute("SELECT CASE WHEN category = 'credit' THEN document::json #> '{request,amount}' END
            FROM (SELECT document, CASE
                WHEN document IS NOT JSON OBJECT THEN 'invalid'
                WHEN document::json->>'direction' = 'top-up' THEN
                    CASE document::json->>'status'
                        WHEN 'pending' THEN 'credit'
                        WHEN 'failed' THEN 'terminal'
                        WHEN 'succeeded' THEN 'terminal'
                        ELSE 'invalid' END
                WHEN document::json->>'direction' = 'withdrawal'
                    AND document::json->>'status' IN ('pending', 'succeeded', 'failed') THEN 'debit'
                ELSE 'invalid' END AS category
                FROM player_records WHERE kind = 'transfer') AS transfers
            WHERE category IN ('credit', 'invalid')");
        while (($amount = $rows->fetchColumn()) !== false) {
            if ($amount === null) {
                throw new DomainException('Cannot classify transfer or find pending credit amount.');
            }
            yield json_decode($amount, true, 64, JSON_THROW_ON_ERROR) ?? [];
        }
    }

    public function accountsOf(PlayerId $player): array
    {
        $rows = $this->sql->rows("SELECT document FROM player_records WHERE kind = 'account'
            AND document::json->>'player_id' = ?", [$player->value]);

        return array_map(static fn (array $row): array => json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR), $rows);
    }

    public function activeReserves(string $engineId, string $matchId, ?ParticipationId $participation): array
    {
        if (str_contains($engineId, "\0") || str_contains($matchId, "\0")) {
            return [];
        }
        $query = "SELECT document FROM player_records
            WHERE kind = 'reserve' AND state = 'active' AND engine_id = ? AND match_id = ?";
        $parameters = [$engineId, $matchId];
        if ($participation !== null) {
            $query .= ' AND participation_id = ?';
            $parameters[] = $participation->value;
        }

        return array_map(static fn (array $row): array => json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR),
            $this->sql->rows($query, $parameters));
    }

    public function readyTransfers(int $now, int $limit): array
    {
        $rows = $this->sql->rows(<<<'SQL'
            SELECT id FROM player_records
            WHERE kind = 'outbox' AND (document::json->>'complete')::boolean = false
              AND greatest((document::json->>'due_at')::bigint, (document::json->>'lease_until')::bigint) <= ?
            ORDER BY greatest((document::json->>'due_at')::bigint, (document::json->>'lease_until')::bigint), id COLLATE "C"
            LIMIT ?
            SQL, [$now, $limit]);

        return array_column($rows, 'id');
    }

    public function orderedJournal(): iterable
    {
        if (!$this->unit->active() || $this->unit->writing()) {
            throw new DomainException('Ordered journal reads require a read snapshot.');
        }
        // A malformed sequence must reach validation without an unsafe bigint cast.
        $this->sql->execute(sprintf(<<<'SQL'
            DECLARE audit_journal NO SCROLL CURSOR FOR
            WITH source AS (
                SELECT id, document, %s AS searchable FROM player_records WHERE kind = 'journal'
            ), postings AS MATERIALIZED (
                SELECT id, document, CASE WHEN searchable IS JSON OBJECT WITH UNIQUE KEYS
                    THEN CASE WHEN json_typeof(searchable::json #> '{entry,lines}') = 'array'
                        THEN (searchable::json->'sequence')::text END END AS token
                FROM source
            )
            SELECT id, CASE WHEN token IS NOT NULL THEN document END AS document FROM postings
            ORDER BY CASE WHEN token ~ '^[1-9][0-9]{0,18}$' THEN token::numeric END NULLS FIRST
            SQL, RestoreJson::SAFE));
        $previous = 0;
        while (($rows = $this->sql->rows('FETCH FORWARD 256 FROM audit_journal')) !== []) {
            foreach ($rows as $row) {
                $record = $this->posting($row);
                if ($record['sequence'] <= $previous) {
                    throw new DomainException('Expected a unique positive journal sequence.');
                }
                $previous = $record['sequence'];
                yield $row['id'] => $record;
            }
        }
        $this->sql->execute('CLOSE audit_journal');
    }

    private function posting(array $row): array
    {
        $record = json_decode($row['document'] ?? '', true, 64);
        $entry = $record['entry'] ?? null;
        if (!is_int($record['sequence'] ?? null) || ($entry['id'] ?? null) !== $row['id']
            || !is_string($entry['asset_id'] ?? null) || !is_string($entry['type'] ?? null)
            || !is_int($entry['timestamp'] ?? null) || !is_array($entry['correlations'] ?? null)
            || !is_array($entry['lines'] ?? null)) {
            throw new DomainException('Malformed journal record.');
        }
        foreach ($entry['lines'] as $line) {
            if (!is_array($line) || !array_key_exists('player_id', $line)
                || ($line['player_id'] !== null && !is_string($line['player_id']))
                || !is_string($line['bucket'] ?? null) || !is_int($line['delta'] ?? null)) {
                throw new DomainException('Malformed journal line.');
            }
        }

        return $record;
    }

    public function nextSequence(): int
    {
        $this->unit->requireWrite();

        return (int) $this->sql->execute("SELECT nextval('history_sequence')")->fetchColumn();
    }
}
