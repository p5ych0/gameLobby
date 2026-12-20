<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use Generator;
use InvalidArgumentException;
use JsonException;
use OverflowException;
use P5ych0\GamePlayer\Funds\JournalEntry;
use P5ych0\GamePlayer\Funds\LedgerProjection;
use P5ych0\GamePlayer\History\HistoryProjection;
use P5ych0\GamePlayer\Storage\RecordKind;
use ValueError;

/** Merge each source with its projection. The snapshot owns and closes all cursors. */
final readonly class RestoredHistoryAudit
{
    private const string MISMATCH = 'Player history differs from its source records.';
    private const string HISTORY = <<<'SQL'
        SELECT kind, id, player_id, occurred_at, sequence_no, event_type, engine_id, match_id, profile, asset_id,
            %s AS document
        FROM player_history
        SQL;

    private PgHistory $history;
    private HistoryProjection $projection;

    public function __construct(private PgUnit $unit)
    {
        $this->history = new PgHistory($unit);
        $this->projection = new HistoryProjection();
    }

    public function verify(): void
    {
        $this->unit->readSnapshot(function (): void {
            $this->verifyJournal();
            $this->verifyGames();
        });
    }

    private function verifyJournal(): void
    {
        $document = 'CASE WHEN ' . RestoreJson::SAFE . ' IS JSON OBJECT WITH UNIQUE KEYS THEN document END';
        $history = $this->rows('statements', sprintf(self::HISTORY, $document) . " WHERE kind = 'journal' ORDER BY sequence_no");
        $ledger = new LedgerProjection();
        $accounts = [];
        foreach ((new PgPlayerStore($this->unit))->orderedJournal() as $id => $record) {
            try {
                $entry = JournalEntry::fromArray($record['entry']);
            } catch (InvalidArgumentException|OverflowException|ValueError $error) {
                throw new DomainException('Invalid restored journal entry.', previous: $error);
            }
            $changes = $this->replay($ledger, $entry, $accounts);
            if (!is_array($record['changes'] ?? null) || !RestoredFields::match($changes, $record['changes'])) {
                throw new DomainException('Journal changes differ from the original posting.');
            }
            $this->compare($history, RecordKind::Journal, (string) $id,
                ['sequence' => $record['sequence'], 'entry' => $entry->toArray(), 'changes' => $changes]);
        }
        if ($history->valid()) {
            throw new DomainException(self::MISMATCH);
        }
    }

    /** Keep previous balances only for the affected accounts. Never copy the entire ledger per entry. */
    private function replay(LedgerProjection $ledger, JournalEntry $entry, array &$accounts): array
    {
        $before = [];
        foreach ($entry->lines as $line) {
            $key = $line->accountKey($entry->asset);
            if (isset($accounts[$key])) {
                $before[$key] = $accounts[$key];
            }
        }
        try {
            $ledger->applyInPlace($accounts, $entry);

            return $ledger->changes($before, $accounts, $entry);
        } catch (OverflowException $error) {
            throw new DomainException('Journal exceeds account capacity during reconciliation.', previous: $error);
        }
    }

    private function verifyGames(): void
    {
        // Associative JSON decoding alone cannot distinguish an empty list from an empty object.
        $records = $this->rows('games', <<<'SQL'
            SELECT id, engine_id, instance_id, player_id, participation_id, seat_id, role, state, match_id,
                CASE WHEN document IS JSON OBJECT WITH UNIQUE KEYS THEN
                    CASE WHEN json_typeof(document::json->'finish') = 'null'
                        OR (json_typeof(document::json #> '{finish,scores}') = 'array'
                            AND json_typeof(document::json #> '{finish,ledger_entries}') = 'array')
                        THEN document END
                END AS document
            FROM player_records WHERE kind = 'game' ORDER BY id COLLATE "C"
            SQL);
        $document = <<<'SQL'
            CASE WHEN document IS JSON OBJECT WITH UNIQUE KEYS THEN
                CASE WHEN json_typeof(document::json->'scores') = 'array'
                    AND json_typeof(document::json->'ledger_entries') = 'array' THEN document END
            END
            SQL;
        // Include unknown kinds so that no row can escape both comparisons.
        $select = sprintf(self::HISTORY, $document) . " WHERE kind <> 'journal' ORDER BY id COLLATE \"C\"";
        $history = $this->rows('participations', $select);
        $games = new RestoredGame();
        foreach ($records as $row) {
            $record = $this->document($row['document']);
            $id = $row['id'];
            unset($row['id'], $row['document']);
            $games->verify($id, array_values($row), $record);
            $this->compare($history, RecordKind::Game, $id, $record);
        }
        if ($history->valid()) {
            throw new DomainException(self::MISMATCH);
        }
    }

    /** Multiple players can have the same settlement sequence. Consume each expected owner exactly once. */
    private function compare(Generator $history, RecordKind $kind, string $id, array $record): void
    {
        $expected = $this->projection->rows($kind, $record);
        while ($expected !== []) {
            $row = $history->current() ?? throw new DomainException(self::MISMATCH);
            $owner = $row['player_id'];
            $item = $expected[$owner] ?? throw new DomainException(self::MISMATCH);
            unset($expected[$owner]);
            $document = $this->document($row['document']);
            unset($row['document']);
            if ($row !== $this->history->columns($kind, $id, $owner, $item) || !RestoredFields::match($item, $document)) {
                throw new DomainException(self::MISMATCH);
            }
            $history->next();
        }
    }

    private function rows(string $cursor, string $select): Generator
    {
        $sql = new Sql($this->unit);
        $sql->execute('DECLARE ' . $cursor . ' NO SCROLL CURSOR FOR ' . $select);
        while (($rows = $sql->rows('FETCH FORWARD 256 FROM ' . $cursor)) !== []) {
            yield from $rows;
        }
    }

    private function document(?string $document): array
    {
        if ($document === null) {
            throw new DomainException('Missing or malformed restored history document.');
        }
        try {
            return json_decode($document, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new DomainException('Invalid restored history document.', previous: $error);
        }
    }
}
