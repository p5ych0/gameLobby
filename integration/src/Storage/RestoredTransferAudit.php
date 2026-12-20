<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use InvalidArgumentException;
use JsonException;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Transfer\Direction;
use P5ych0\GamePlayer\Transfer\TransferOperation;
use P5ych0\GamePlayer\Transfer\TransferPosting;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GamePlayer\Transfer\TransferResult;
use P5ych0\GamePlayer\Transfer\TransferStatus;

/** Offline control for a restored database. Never call this full-history audit on the request path. */
final readonly class RestoredTransferAudit
{
    // Allow one tick of the whole-second PostgreSQL scheduler clock across a restore.
    private const int CLOCK_SKEW_SECONDS = 1;

    public function __construct(private PgUnit $unit)
    {
    }

    /** The snapshot transaction owns the cursor. Commit or rollback closes it. */
    public function verify(): void
    {
        $this->unit->readSnapshot(function (): void {
            $sql = new Sql($this->unit);
            $now = $sql->one('SELECT work_time() AS now')['now'];
            if ($sql->one("SELECT 1 FROM player_records WHERE kind = 'account'
                AND player_id IS DISTINCT FROM document::json->>'player_id' LIMIT 1") !== null) {
                throw new DomainException('Invalid restored account owner projection.');
            }
            $sql->execute(<<<'SQL'
                DECLARE restored_transfers NO SCROLL CURSOR FOR
                SELECT t.id, t.player_id, t.state, w.subject, w.ready_at, w.lease, w.failures,
                    CASE WHEN t.document IS JSON OBJECT WITH UNIQUE KEYS THEN
                        CASE WHEN json_typeof(t.document::json->'ledger_entries') = 'array' THEN t.document END
                    END AS transfer,
                    CASE WHEN p.document IS JSON OBJECT WITH UNIQUE KEYS THEN p.document END AS profile,
                    CASE WHEN o.document IS JSON OBJECT WITH UNIQUE KEYS THEN o.document END AS outbox
                FROM (SELECT * FROM player_records WHERE kind = 'transfer') t
                FULL JOIN (SELECT * FROM player_records WHERE kind = 'outbox') o ON o.id = t.id
                FULL JOIN (SELECT * FROM work_schedule WHERE kind = 'transfer') w
                    ON w.subject = COALESCE(t.id, o.id)
                LEFT JOIN player_records p ON p.kind = 'profile' AND p.id = t.player_id
                SQL);
            while (($batch = $sql->rows('FETCH FORWARD 256 FROM restored_transfers')) !== []) {
                foreach ($batch as $row) {
                    $pending = $this->checkTransfer($row);
                    $this->checkOutbox($row, $pending, $now);
                }
            }
            $this->verifyPostings($sql);
        });
    }

    /** Check both directions. An orphan hold or a terminal posting cannot disappear from the receipt. */
    private function verifyPostings(Sql $sql): void
    {
        $sql->execute(sprintf(<<<'SQL'
            DECLARE restored_postings NO SCROLL CURSOR FOR
            SELECT t.document AS transfer, receipt.ordinal, j.id,
                CASE WHEN j.document IS JSON OBJECT WITH UNIQUE KEYS THEN j.document END AS journal
            FROM (SELECT document FROM player_records WHERE kind = 'transfer') t
            CROSS JOIN LATERAL json_array_elements_text(t.document::json->'ledger_entries')
                WITH ORDINALITY AS receipt(id, ordinal)
            FULL JOIN (
                SELECT id, document FROM player_records
                -- Independent MoneyBook entries may reuse the type or a similar ID without a provider operation.
                WHERE kind = 'journal' AND id ~ '^transfer-(withdrawal-(hold|succeeded|failed)|top-up-succeeded)-[0-9a-f]{64}$'
                    AND %s::json #>> '{entry,correlations,operation_id}' IS NOT NULL
            ) j ON j.id = receipt.id
            SQL, RestoreJson::SAFE));
        while (($batch = $sql->rows('FETCH FORWARD 256 FROM restored_postings')) !== []) {
            foreach ($batch as $row) {
                $this->checkPosting($row);
            }
        }
    }

    private function checkPosting(array $row): void
    {
        $operation = TransferOperation::fromArray($this->document($row, 'transfer'));
        $journal = $this->document($row, 'journal');
        $entry = $journal['entry'] ?? null;
        $time = $entry['timestamp'] ?? null;
        if (!is_int($time) || $time < 1) {
            throw new DomainException('Invalid restored transfer posting time.');
        }
        $expected = $operation->direction === Direction::Withdrawal && $row['ordinal'] === 1
            ? TransferPosting::holdEntry($operation->request, $time)
            : TransferPosting::finishEntry(new TransferResult($operation->request, $operation->direction, $operation->status), $time);
        if ($expected === null || $row['id'] !== $expected->id->value
            || ($journal['fingerprint'] ?? null) !== $expected->fingerprint()) {
            throw new DomainException('Transfer receipt does not match the original posting.');
        }
        if (!RestoredFields::match($expected->toArray(), $entry)) {
            throw new DomainException('Restored posting differs from the original transfer.');
        }
    }

    private function checkTransfer(array $row): bool
    {
        $transfer = $this->document($row, 'transfer');
        $request = $transfer['request'] ?? null;
        $status = $transfer['status'] ?? null;
        $direction = $transfer['direction'] ?? null;
        if (!is_string($status) || TransferStatus::tryFrom($status) === null || $status !== $row['state']
            || !is_string($direction) || Direction::tryFrom($direction) === null) {
            throw new DomainException('Invalid restored transfer direction or state projection.');
        }
        if (!is_array($request) || ($request['operation_id'] ?? null) !== $row['id']
            || !is_string($request['player_id'] ?? null) || $request['player_id'] !== $row['player_id']
            || !is_string($request['provider_id'] ?? null) || !is_array($request['amount'] ?? null)) {
            throw new DomainException('Invalid restored transfer request, key or owner projection.');
        }
        try {
            TransferRequest::fromArray($request);
            $this->checkReceipt($transfer);
        } catch (InvalidArgumentException $error) {
            throw new DomainException('Invalid restored transfer request or receipt.', previous: $error);
        }
        $profile = $this->document($row, 'profile');
        $ownerStatus = $profile['status'] ?? null;
        $pending = $status === TransferStatus::Pending->value;
        if (($profile['id'] ?? null) !== $row['player_id'] || !is_string($ownerStatus)
            || ProfileStatus::tryFrom($ownerStatus) === null || ($pending && $ownerStatus === ProfileStatus::Closed->value)) {
            throw new DomainException('Invalid restored transfer owner or pending transfer on a closed profile.');
        }

        return $pending;
    }

    private function checkReceipt(array $transfer): void
    {
        if (!array_key_exists('provider_ref', $transfer)) {
            throw new DomainException('Missing provider reference field.');
        }
        if ($transfer['provider_ref'] !== null) {
            if (!is_string($transfer['provider_ref'])) {
                throw new DomainException('Invalid provider reference.');
            }
            new OperationId($transfer['provider_ref']);
        }
        // Withdrawals have a hold and another posting on either terminal outcome.
        $count = $transfer['direction'] === Direction::Withdrawal->value
            ? 1 + (int) ($transfer['status'] !== TransferStatus::Pending->value)
            : (int) ($transfer['status'] === TransferStatus::Succeeded->value);
        $entries = $transfer['ledger_entries'] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || count($entries) !== $count) {
            throw new DomainException('Transfer postings disagree with direction or status.');
        }
        foreach ($entries as $entry) {
            if (!is_string($entry)) {
                throw new DomainException('Invalid transfer posting ID.');
            }
            new OperationId($entry);
        }
    }

    private function checkOutbox(array $row, bool $pending, int $now): void
    {
        $work = $this->document($row, 'outbox');
        if (($work['operation_id'] ?? null) !== $row['id'] || ($work['complete'] ?? null) !== !$pending
            || ($row['subject'] !== null) !== $pending) {
            throw new DomainException('Restored transfer and outbox or work schedule disagree.');
        }
        foreach (['attempts', 'due_at', 'lease_until'] as $key) {
            if (!is_int($work[$key] ?? null) || $work[$key] < 0) {
                throw new DomainException('Invalid restored transfer outbox counter or deadline.');
            }
        }
        // A terminal confirmation can commit before its worker releases the lease.
        $token = $work['lease_token'] ?? null;
        if (!array_key_exists('lease_token', $work) || ($token === null) !== ($work['lease_until'] === 0)
            || ($token !== null && (!is_string($token) || preg_match('/\A[0-9a-f]{32}\z/', $token) !== 1 || $work['attempts'] === 0))) {
            throw new DomainException('Invalid restored transfer outbox lease.');
        }
        if ($pending && $work['attempts'] === PHP_INT_MAX) {
            throw new DomainException('Restored outbox cannot issue another delivery attempt.');
        }
        if ($pending) {
            $this->checkSchedule($row, max($work['due_at'], $work['lease_until']), $now);
        }
    }

    private function checkSchedule(array $row, int $due, int $now): void
    {
        $claimed = $row['lease'] !== null;
        $failures = $row['failures'];
        $override = $claimed || $failures > 0;
        $latest = $now + self::CLOCK_SKEW_SECONDS;
        // An outbox write resets both overrides. Only already eligible work could have been claimed.
        if ($failures < 0 || $row['ready_at'] < 0
            || ($claimed && preg_match('/\A[0-9a-f]{32}\z/', $row['lease']) !== 1)
            || (!$override && $row['ready_at'] !== $due)
            || ($override && $due > $latest)) {
            throw new DomainException('Restored transfer schedule differs from its outbox.');
        }
        if (!$override) {
            return;
        }
        // Reclaiming a failed job keeps its failure count but replaces the backoff with a short lease.
        $delay = $claimed ? WorkSchedule::LEASE_SECONDS : WorkSchedule::retryDelay($failures);
        if ($row['ready_at'] > $latest + $delay) {
            throw new DomainException('Restored transfer schedule exceeds its allowed delay.');
        }
    }

    private function document(array $row, string $kind): array
    {
        if ($row[$kind] === null) {
            throw new DomainException('Missing or malformed restored ' . $kind . ' document.');
        }
        try {
            return json_decode($row[$kind], true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new DomainException('Invalid restored ' . $kind . ' document.', previous: $error);
        }
    }
}
