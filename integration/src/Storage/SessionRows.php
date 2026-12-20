<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;

final readonly class SessionRows
{
    private Sql $sql;

    public function __construct(private PgUnit $unit)
    {
        $this->sql = new Sql($unit);
    }

    public function restore(array $table, array $row): array
    {
        if ($table['match'] === null) {
            return $table;
        }
        $context = $table['match']['context'];
        if ($this->unit->writing()) {
            $this->unit->lock('session', $context['session_id']);
            $row = $this->sql->one('SELECT * FROM game_sessions WHERE id = ?', [$context['session_id']]);
        }
        if ($row === null || $row['id'] !== $context['session_id'] || $row['table_id'] !== $table['id']
            || $row['match_id'] !== $context['match_id']) {
            throw new DomainException('The private session does not belong to this table and match.');
        }
        $checkpoint = json_decode($row['checkpoint'], true, 64, JSON_THROW_ON_ERROR);
        if (($checkpoint['revision'] ?? null) !== (int) $row['revision']) {
            throw new DomainException('Session metadata differs from its exact checkpoint.');
        }
        $table['match']['session'] = $checkpoint;

        return $table;
    }

    public function save(array $table): void
    {
        $this->unit->requireWrite();
        if ($table['match'] === null) {
            return;
        }
        $match = $table['match'];
        $context = $match['context'];
        $this->unit->lock('session', $context['session_id']);
        $statement = $this->sql->execute('INSERT INTO game_sessions (id, table_id, match_id, revision, checkpoint) VALUES (?, ?, ?, ?, ?)
            ON CONFLICT (id) DO UPDATE SET revision = EXCLUDED.revision, checkpoint = EXCLUDED.checkpoint
            WHERE game_sessions.table_id = EXCLUDED.table_id AND game_sessions.match_id = EXCLUDED.match_id
                AND game_sessions.revision <= EXCLUDED.revision', [$context['session_id'], $table['id'], $context['match_id'],
            $match['session']['revision'], json_encode($match['session'], JSON_THROW_ON_ERROR)]);
        if ($statement->rowCount() !== 1) {
            throw new DomainException('Session identity or revision conflict.');
        }
        $this->unit->faults->hit('after-session');
    }
}
