<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use InvalidArgumentException;
use JsonException;
use P5ych0\GamePlayer\Storage\UniqueClaim;
use P5ych0\GamePlayer\Transfer\Direction;
use P5ych0\GamePlayer\Transfer\ProviderReference;
use P5ych0\GamePlayer\Transfer\TransferRequest;

/** Offline verification of local ownership. No claim creation or provider calls. */
final readonly class RestoredReferenceAudit
{
    private const int BATCH = 512;
    private const string MISMATCH = 'Restored provider reference does not match its unique claim.';

    public function __construct(private PgUnit $unit)
    {
    }

    public function verify(): void
    {
        $this->unit->readSnapshot(function (): void {
            $sql = new Sql($this->unit);
            $sql->execute(<<<'SQL'
                DECLARE restored_references NO SCROLL CURSOR FOR
                SELECT id, CASE WHEN document IS JSON OBJECT WITH UNIQUE KEYS THEN document END AS transfer
                FROM player_records WHERE kind = 'transfer'
                SQL);
            $matched = 0;
            while (($batch = $sql->rows('FETCH FORWARD ' . self::BATCH . ' FROM restored_references')) !== []) {
                $matched += $this->checkBatch($sql, $batch);
            }

            // Each verified fingerprint includes the unique transfer ID. Two different receipts cannot
            // match the same claim, even across batches. Equal counts therefore exclude orphan claims.
            $counts = $sql->one(<<<'SQL'
                SELECT count(*) FILTER (WHERE scope = ?) AS total, count(*) FILTER (WHERE scope IS NULL) AS invalid
                FROM (
                    SELECT CASE WHEN document IS JSON OBJECT WITH UNIQUE KEYS THEN document::json->>'scope' END AS scope
                    FROM player_records WHERE kind = 'unique'
                ) claims
                SQL, [ProviderReference::SCOPE]);
            if ($counts['invalid'] !== 0) {
                throw new DomainException(self::MISMATCH);
            }
            if ($matched !== $counts['total']) {
                throw new DomainException('Restored provider reference claim has no matching transfer.');
            }
        });
    }

    private function checkBatch(Sql $sql, array $batch): int
    {
        $expected = [];
        foreach ($batch as $row) {
            $reference = $this->reference($row);
            if ($reference === null) {
                continue;
            }
            $key = UniqueClaim::key(ProviderReference::SCOPE, $reference->identity);
            if (isset($expected[$key])) {
                throw new DomainException(self::MISMATCH);
            }
            $expected[$key] = $reference->fingerprint;
        }
        if ($expected === []) {
            return 0;
        }
        $markers = implode(',', array_fill(0, count($expected), '?'));
        $claims = $sql->rows("SELECT id, CASE WHEN document IS JSON OBJECT WITH UNIQUE KEYS THEN document END AS claim
            FROM player_records WHERE kind = 'unique' AND id IN ($markers)", array_keys($expected));
        if (count($claims) !== count($expected)) {
            throw new DomainException(self::MISMATCH);
        }
        foreach ($claims as $row) {
            $claim = $this->decode($row['claim']);
            if (($claim['scope'] ?? null) !== ProviderReference::SCOPE || ($claim['fingerprint'] ?? null) !== $expected[$row['id']]) {
                throw new DomainException(self::MISMATCH);
            }
        }

        return count($claims);
    }

    private function reference(array $row): ?ProviderReference
    {
        $transfer = $this->decode($row['transfer']);
        $request = $transfer['request'] ?? null;
        if (!array_key_exists('provider_ref', $transfer) || !is_array($request) || ($request['operation_id'] ?? null) !== $row['id']) {
            throw new DomainException(self::MISMATCH);
        }
        if ($transfer['provider_ref'] === null) {
            return null;
        }
        if (!is_string($transfer['provider_ref']) || !is_string($transfer['direction'] ?? null)
            || !is_string($request['provider_id'] ?? null) || !is_string($request['player_id'] ?? null)
            || !is_array($request['amount'] ?? null)) {
            throw new DomainException(self::MISMATCH);
        }
        $direction = Direction::tryFrom($transfer['direction']) ?? throw new DomainException(self::MISMATCH);
        try {
            return new ProviderReference(TransferRequest::fromArray($request), $direction, $transfer['provider_ref']);
        } catch (InvalidArgumentException $error) {
            throw new DomainException(self::MISMATCH, previous: $error);
        }
    }

    private function decode(?string $json): array
    {
        if ($json === null) {
            throw new DomainException(self::MISMATCH);
        }
        try {
            return json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new DomainException(self::MISMATCH, previous: $error);
        }
    }
}
