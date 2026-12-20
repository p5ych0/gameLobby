<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use InvalidArgumentException;
use OverflowException;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\Funds\MatchSettlement;
use P5ych0\GamePlayer\Funds\ParticipationRole;
use P5ych0\GamePlayer\Funds\Payout;
use P5ych0\GamePlayer\Funds\Reservation;
use P5ych0\GamePlayer\Funds\ReservationState;
use P5ych0\GamePlayer\Funds\Settlements;
use P5ych0\GamePlayer\Funds\SettlementValidation;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Identity\ReservationId;
use P5ych0\GamePlayer\Storage\RecordKind;
use TypeError;
use ValueError;

/** Run after checking all reservation documents within the same read snapshot. */
final readonly class RestoredSettlements
{
    private const string INVALID = 'Restored settlement differs from its payouts or postings.';

    public function __construct(private Sql $sql)
    {
    }

    public function verify(int $settled): void
    {
        $this->sql->execute(<<<'SQL'
            DECLARE restored_settlements NO SCROLL CURSOR FOR
            SELECT id, CASE WHEN document IS JSON OBJECT WITH UNIQUE KEYS THEN document END AS document,
                engine_id, instance_id, player_id, participation_id, seat_id, role, state, match_id
            FROM player_records WHERE kind = 'settlement'
            SQL);
        while (($rows = $this->sql->rows('FETCH FORWARD 64 FROM restored_settlements')) !== []) {
            $settled -= $this->checkBatch($rows);
        }
        // Payouts are unique per match and each settled reservation belongs to exactly one match key.
        if ($settled !== 0) {
            throw new DomainException(self::INVALID);
        }
    }

    private function checkBatch(array $rows): int
    {
        $items = $ids = $entries = [];
        foreach ($rows as $row) {
            $data = json_decode($row['document'] ?? '', true, 64);
            $match = $this->match($row, $data ?? []);
            $items[] = [$match, $data['ledger_entries']];
            foreach ($match->payouts as $payout) {
                $ids[] = $payout->reservation->value;
            }
            foreach ($data['ledger_entries'] as $entry) {
                if (!is_string($entry)) {
                    throw new DomainException(self::INVALID);
                }
                $entries[] = $entry;
            }
        }
        $reserves = $this->read(RecordKind::Reserve, $ids);
        $journal = $this->read(RecordKind::Journal, $entries);
        foreach ($items as [$match, $receipt]) {
            $this->settled($match, $receipt, $reserves);
            $this->postings($match, $receipt, $journal);
        }

        return count($ids);
    }

    private function match(array $row, array $data): MatchSettlement
    {
        $result = $data['result'] ?? [];
        $engine = $result['engine'] ?? [];
        try {
            $match = new MatchSettlement(
                new EngineReference($engine['engine_id'] ?? null, $engine['instance_id'] ?? null),
                $result['match_id'] ?? null,
                $result['outcome'] ?? null,
                $result['completed_at'] ?? null,
                array_map($this->payout(...), $result['payouts'] ?? null),
            );
        } catch (InvalidArgumentException|OverflowException|TypeError|ValueError $error) {
            throw new DomainException(self::INVALID, previous: $error);
        }
        if ($row['id'] !== $match->engine->matchKey($match->matchId)
            || !RestoredFields::match($match->toArray(), $result) || ($data['fingerprint'] ?? null) !== $match->fingerprint()
            || !is_array($data['ledger_entries'] ?? null) || $data['ledger_entries'] === []
            || array_slice(array_values($row), 2) !== (new PlayerMetadata())->fields(RecordKind::Settlement, $data)) {
            throw new DomainException(self::INVALID);
        }

        return $match;
    }

    private function payout(array $data): Payout
    {
        return new Payout(
            new ReservationId($data['reservation_id'] ?? null),
            new PlayerId($data['player_id'] ?? null),
            new ParticipationId($data['participation_id'] ?? null),
            Amount::fromArray($data['initial'] ?? null),
            Amount::fromArray($data['returned'] ?? null),
            ParticipationRole::from($data['role'] ?? null),
        );
    }

    private function read(RecordKind $kind, array $ids): array
    {
        $result = [];
        foreach (array_chunk($ids, 512) as $chunk) {
            $markers = implode(',', array_fill(0, count($chunk), '?'));
            $rows = $this->sql->rows("SELECT id, document FROM player_records WHERE kind = ? AND id IN ($markers)",
                [$kind->value, ...$chunk]);
            foreach ($rows as $row) {
                $result[$row['id']] = json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR);
            }
        }

        return $result;
    }

    private function settled(MatchSettlement $match, array $receipt, array $reserves): void
    {
        $participants = [];
        foreach ($match->payouts as $payout) {
            $data = $reserves[$payout->reservation->value] ?? throw new DomainException(self::INVALID);
            $reserve = Reservation::fromArray($data);
            if ($reserve->state !== ReservationState::Settled || ($receipt[$payout->initial->asset->value] ?? null) !== $reserve->ledgerEntries[1]) {
                throw new DomainException(self::INVALID);
            }
            // Reuse the settlement-time participant checks on a transient pre-settlement value.
            $participants[] = new Reservation($reserve->request, ReservationState::Active, $reserve->matchId);
        }
        (new SettlementValidation())->require($match, $participants);
    }

    private function postings(MatchSettlement $match, array $receipt, array $journal): void
    {
        $time = $journal[reset($receipt)]['entry']['timestamp'] ?? null;
        if (!is_int($time) || $time < 1) {
            throw new DomainException(self::INVALID);
        }
        $expected = Settlements::postings($match, $time);
        if (count($receipt) !== count($expected)) {
            throw new DomainException(self::INVALID);
        }
        foreach ($expected as $asset => $posting) {
            $id = $posting->id->value;
            if (($receipt[$asset] ?? null) !== $id || !RestoredFields::match($posting->toArray(), $journal[$id]['entry'] ?? [])) {
                throw new DomainException(self::INVALID);
            }
        }
    }
}
