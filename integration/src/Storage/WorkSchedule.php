<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;

/** Short leases distribute due IDs. Domain locks and receipts decide whether an effect is still needed. */
final readonly class WorkSchedule
{
    private const int BATCH = 8;
    private const int LEASE_SECONDS = 30;
    private const int MAX_RETRY_SECONDS = 300;
    private Sql $sql;

    public function __construct(private PgUnit $unit)
    {
        $this->sql = new Sql($unit);
    }

    public function claim(string $kind): array
    {
        if ($this->unit->active()) {
            throw new DomainException('Work must be claimed outside business transactions.');
        }

        return $this->unit->run(fn (): array => $this->sql->rows(<<<'SQL'
            WITH due AS (
                SELECT kind, subject, ready_at FROM work_schedule
                WHERE kind = ? AND ready_at <= work_time()
                ORDER BY ready_at, subject LIMIT ? FOR UPDATE SKIP LOCKED
            ), claimed AS (
            UPDATE work_schedule w SET lease = ?, ready_at = work_time() + ?
            FROM due WHERE w.kind = due.kind AND w.subject = due.subject
            RETURNING w.kind, w.subject, w.lease, due.ready_at AS priority
            ) SELECT kind, subject, lease FROM claimed ORDER BY priority, subject
            SQL, [$kind, self::BATCH, bin2hex(random_bytes(16)), self::LEASE_SECONDS]));
    }

    /** Revalidate immediately before dispatch; elapsed or replaced batch tokens cannot start work. */
    public function start(array $work): bool
    {
        if ($this->unit->active()) {
            throw new DomainException('Work must start outside business transactions.');
        }

        return $this->unit->run(fn (): bool => $this->lockLease($work) && $this->sql->execute(<<<'SQL'
            UPDATE work_schedule SET ready_at = work_time() + ?
            WHERE kind = ? AND subject = ? AND lease = ? AND ready_at > work_time()
            SQL, [self::LEASE_SECONDS, $work['kind'], $work['subject'], $work['lease']])->rowCount() === 1);
    }

    public function item(string $table): string
    {
        $placement = $this->sql->one("SELECT id FROM catalog_records
            WHERE kind = 'item' AND engine_id = 'cards' AND instance_id = ? AND status <> 'removed'", [$table]);

        return $placement['id'] ?? throw new DomainException('Missing scheduled table placement.');
    }

    /** A save replaces the token in the business transaction. Only an unchanged table needs acknowledgement. */
    public function checked(array $work, int $startedAt): void
    {
        $this->unit->run(fn (): bool => $this->lockLease($work) && $this->sql->execute(<<<'SQL'
            UPDATE work_schedule SET ready_at = maintenance_time(subject, deadline, ?), failures = 0, lease = NULL
            WHERE kind = 'maintenance' AND subject = ? AND lease = ? AND ready_at > work_time()
            SQL, [$startedAt, $work['subject'], $work['lease']]));
    }

    public function failed(array $work): void
    {
        $this->unit->run(fn (): bool => $this->lockLease($work) && $this->sql->execute(<<<'SQL'
            UPDATE work_schedule SET ready_at = work_time() + least(?, 2 << least(8, failures)),
                failures = failures + 1, lease = NULL
            WHERE kind = ? AND subject = ? AND lease = ? AND ready_at > work_time()
            SQL, [self::MAX_RETRY_SECONDS, $work['kind'], $work['subject'], $work['lease']]));
    }

    /** The expiry UPDATE gets a fresh statement clock after any row-lock wait. */
    private function lockLease(array $work): bool
    {
        return $this->sql->one('SELECT subject FROM work_schedule
            WHERE kind = ? AND subject = ? AND lease = ? FOR UPDATE',
            [$work['kind'], $work['subject'], $work['lease']]) !== null;
    }
}
