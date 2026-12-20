<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;

/** Short leases distribute due IDs. Domain locks and receipts decide whether an effect is still needed. */
final readonly class WorkSchedule
{
    public const int LEASE_SECONDS = 30;

    private const int BATCH = 8;
    private const int FIRST_RETRY_SECONDS = 2;
    private const int MAX_RETRY_SHIFT = 8;
    private const int MAX_RETRY_SECONDS = 300;
    // work_schedule.failures is a PostgreSQL integer. Further failures retain the maximum backoff.
    private const int MAX_FAILURES = 2_147_483_647;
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

        return $this->unit->run(fn (): bool => $this->lockLease($work) !== null && $this->sql->execute(<<<'SQL'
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
        $this->unit->run(fn (): bool => $this->lockLease($work) !== null && $this->sql->execute(<<<'SQL'
            UPDATE work_schedule SET ready_at = maintenance_time(subject, deadline, ?), failures = 0, lease = NULL
            WHERE kind = 'maintenance' AND subject = ? AND lease = ? AND ready_at > work_time()
            SQL, [$startedAt, $work['subject'], $work['lease']]));
    }

    /** Use the recorded count, including the failure that scheduled this retry. */
    public static function retryDelay(int $failures): int
    {
        if ($failures < 1) {
            throw new DomainException('A retry requires a positive failure count.');
        }
        // Bound the shift before applying the cap, even for very large counters.
        return min(self::MAX_RETRY_SECONDS, self::FIRST_RETRY_SECONDS << min(self::MAX_RETRY_SHIFT, $failures - 1));
    }

    public function failed(array $work): void
    {
        $this->unit->run(function () use ($work): void {
            $failures = $this->lockLease($work);
            if ($failures === null) {
                return;
            }
            $next = min(self::MAX_FAILURES, $failures + 1);
            $this->sql->execute(<<<'SQL'
                UPDATE work_schedule SET ready_at = work_time() + ?, failures = ?, lease = NULL
                WHERE kind = ? AND subject = ? AND lease = ? AND ready_at > work_time()
                SQL, [self::retryDelay($next), $next, $work['kind'], $work['subject'], $work['lease']]);
        });
    }

    /** Read failures under the row lock. The expiry UPDATE still gets a fresh clock after any wait. */
    private function lockLease(array $work): ?int
    {
        $row = $this->sql->one('SELECT failures FROM work_schedule
            WHERE kind = ? AND subject = ? AND lease = ? FOR UPDATE',
            [$work['kind'], $work['subject'], $work['lease']]);

        return $row['failures'] ?? null;
    }
}
