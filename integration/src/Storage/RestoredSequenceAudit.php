<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;

/** Sequence state is not MVCC data. Stop writers and discard cached sessions before checking a restore. */
final readonly class RestoredSequenceAudit
{
    public function __construct(private PgUnit $unit)
    {
    }

    public function verify(): void
    {
        $this->unit->readSnapshot(function (): void {
            $sql = new Sql($this->unit);
            $next = $this->nextAvailable($sql);
            if ($next <= $this->lastUsed($sql)) {
                throw new DomainException('Restored history sequence is behind issued numbers.');
            }
        });
    }

    private function nextAvailable(Sql $sql): int
    {
        $row = $sql->one(<<<'SQL'
            SELECT last_value, is_called, seqincrement, seqmin, seqmax, seqcycle, seqcache
            FROM history_sequence JOIN pg_catalog.pg_sequence ON seqrelid = 'history_sequence'::regclass
            SQL);
        // With CACHE 2, successive postings by sessions A, B, A can receive 1, 3, 2 despite owner locks.
        if ($row === null || $row['seqcycle'] || $row['seqcache'] !== 1 || $row['seqincrement'] <= 0 || $row['seqmin'] < 1
            || $row['last_value'] < $row['seqmin'] || $row['last_value'] > $row['seqmax']) {
            throw new DomainException('Invalid history sequence parameters.');
        }
        if (!$row['is_called']) {
            return $row['last_value'];
        }
        // Compare headroom before adding, even at the signed bigint limit.
        if ($row['seqmax'] - $row['last_value'] < $row['seqincrement']) {
            throw new DomainException('Restored history sequence is exhausted.');
        }

        return $row['last_value'] + $row['seqincrement'];
    }

    private function lastUsed(Sql $sql): int
    {
        // Count source records only. One posting can produce many statement rows with the same sequence.
        $row = $sql->one(sprintf(<<<'SQL'
            WITH source AS (
                SELECT kind, id, %s AS searchable
                FROM player_records WHERE kind IN ('journal', 'game', 'operation_log', 'reconciliation')
            ), issued AS MATERIALIZED (
                SELECT kind, id, CASE WHEN searchable IS JSON OBJECT WITH UNIQUE KEYS
                    THEN (searchable::json->'sequence')::text END AS token
                FROM source
            ), numbers AS (
                SELECT CASE WHEN token ~ '^[1-9][0-9]{0,18}$'
                    AND (kind NOT IN ('operation_log','reconciliation') OR id = token)
                    THEN token::numeric END AS value
                FROM issued
            )
            SELECT count(*) AS sources, count(DISTINCT value) AS distinct_numbers, coalesce(max(value), 0)::text AS highest
            FROM numbers
            SQL, RestoreJson::SAFE));
        $highest = filter_var($row['highest'], FILTER_VALIDATE_INT);
        if ($highest === false || $row['sources'] !== $row['distinct_numbers']) {
            throw new DomainException('Invalid or repeated history number or log key.');
        }

        return $highest;
    }
}
