<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use InvalidArgumentException;
use OverflowException;
use P5ych0\GamePlayer\Funds\AccountKey;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\Bucket;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\Funds\IntegerMath;
use P5ych0\GamePlayer\Funds\ParticipationRole;
use P5ych0\GamePlayer\Funds\PlayRequest;
use P5ych0\GamePlayer\Funds\Reservation;
use P5ych0\GamePlayer\Funds\ReservationIndex;
use P5ych0\GamePlayer\Funds\Reservations;
use P5ych0\GamePlayer\Funds\ReservationState;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Identity\ReservationId;
use P5ych0\GamePlayer\Profile\PlayerProfile;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Storage\UniqueClaim;
use TypeError;
use ValueError;

final readonly class RestoredReserveAudit
{
    private const string INVALID = 'Invalid restored reservation or owner.';
    private const string INDEX = 'Invalid restored reservation index.';
    private const string POSTING = 'Reservation differs from its journal movements.';
    private const string BALANCE = 'Reserved play balance differs from open reservations.';

    public function __construct(private PgUnit $unit)
    {
    }

    public function verify(): void
    {
        $this->unit->readSnapshot(function (): void {
            $sql = new Sql($this->unit);
            $this->open($sql);
            $held = [];
            $settled = 0;
            while (($rows = $sql->rows('FETCH FORWARD 128 FROM restored_reserves')) !== []) {
                $matches = [];
                foreach ($rows as $row) {
                    $reserve = $this->reservation($row);
                    $open = in_array($reserve->state, [ReservationState::Held, ReservationState::Active], true);
                    $this->owner($row, $open);
                    if ($reserve->matchId !== null) {
                        $matches[] = $reserve;
                    }
                    $this->indices($reserve, $row, $open);
                    $this->postings($reserve, $row, $open);
                    if ($open) {
                        $this->accumulate($reserve->request, $held);
                    } elseif ($reserve->state === ReservationState::Settled) {
                        ++$settled;
                    }
                }
                $this->bindings($sql, $matches);
            }
            $this->balances($sql, $held);
            (new RestoredSettlements($sql))->verify($settled);
            (new RestoredTableFunding($sql))->verify();
        });
    }

    private function open(Sql $sql): void
    {
        $sql->execute(<<<'SQL'
            DECLARE restored_reserves NO SCROLL CURSOR FOR
            WITH reserves AS (
                SELECT *, CASE WHEN document IS JSON OBJECT WITH UNIQUE KEYS THEN document::json END AS data
                FROM player_records WHERE kind = 'reserve'
            ), claims AS (
                SELECT id, CASE WHEN document IS JSON OBJECT WITH UNIQUE KEYS THEN document::json END AS data
                FROM player_records WHERE kind = 'reserve_index'
            ), indices AS (
                SELECT data->>'reservation_id' AS rid, json_object_agg(id, data) AS keys
                FROM claims GROUP BY data->>'reservation_id'
            )
            SELECT r.id, r.data, i.keys, CASE WHEN p.document IS JSON OBJECT WITH UNIQUE KEYS THEN p.document END AS owner,
                j.document AS first_entry, f.document AS last_entry,
                r.engine_id, r.instance_id, r.player_id, r.participation_id, r.seat_id, r.role, r.state, r.match_id
            FROM reserves r FULL JOIN indices i ON i.rid = r.id
            LEFT JOIN player_records p ON p.kind = 'profile' AND p.id = r.player_id
            LEFT JOIN player_records j ON j.kind = 'journal' AND j.id = r.data #>> '{ledger_entries,0}'
            LEFT JOIN player_records f ON f.kind = 'journal' AND f.id = r.data #>> '{ledger_entries,1}'
            SQL);
    }

    private function reservation(array $row): Reservation
    {
        $data = json_decode($row['data'] ?? '', true, 64);
        $request = $data['request'] ?? [];
        $engine = $request['engine'] ?? [];
        try {
            $hold = new PlayRequest(
                new ReservationId($request['id'] ?? null),
                new PlayerId($request['player_id'] ?? null),
                new EngineReference($engine['engine_id'] ?? null, $engine['instance_id'] ?? null),
                new ParticipationId($request['participation_id'] ?? null),
                $request['seat_id'] ?? null,
                Amount::fromArray($request['amount'] ?? null),
                $request['expires_at'] ?? null,
                ParticipationRole::from($request['role'] ?? null),
            );
            $reserve = new Reservation($hold, ReservationState::from($data['state'] ?? null),
                $data['match_id'] ?? null, $data['ledger_entries'] ?? null);
        } catch (InvalidArgumentException|TypeError|ValueError $error) {
            throw new DomainException(self::INVALID, previous: $error);
        }
        $metadata = (new PlayerMetadata())->fields(RecordKind::Reserve, $reserve->toArray());
        if ($row['id'] !== $hold->id->value
            || !RestoredFields::match($reserve->toArray(), $data) || array_slice(array_values($row), -8) !== $metadata) {
            throw new DomainException(self::INVALID);
        }

        return $reserve;
    }

    private function owner(array $row, bool $open): void
    {
        $data = json_decode($row['owner'] ?? '', true, 64);
        try {
            $owner = new PlayerProfile(new PlayerId($data['id'] ?? null), $data['display_name'] ?? null,
                ProfileStatus::from($data['status'] ?? null));
        } catch (InvalidArgumentException|TypeError|ValueError $error) {
            throw new DomainException(self::INVALID, previous: $error);
        }
        if ($row['player_id'] !== $owner->id->value || ($open && $owner->status === ProfileStatus::Closed)) {
            throw new DomainException(self::INVALID);
        }
    }

    /** The bank may have no personal game history. Check its binding alongside every other participant. */
    private function bindings(Sql $sql, array $matches): void
    {
        if ($matches === []) {
            return;
        }
        $expected = [];
        foreach ($matches as $reserve) {
            $engine = $reserve->request->engine;
            $expected[] = [
                'binding' => UniqueClaim::key('match-instance', [$engine->engineId, $reserve->matchId]),
                'instance' => $engine->instanceId,
                'receipt' => $engine->matchKey($reserve->matchId),
                'settled' => $reserve->state === ReservationState::Settled,
            ];
        }
        $bad = $sql->one(<<<'SQL'
            SELECT 1 FROM json_to_recordset(?::json) AS e(binding text, instance text, receipt text, settled boolean)
            LEFT JOIN player_records u ON u.kind = 'unique' AND u.id = e.binding
            LEFT JOIN player_records s ON s.kind = 'settlement' AND s.id = e.receipt
            WHERE (s.id IS NOT NULL) <> e.settled OR u.document::json->>'scope' IS DISTINCT FROM 'match-instance'
                OR u.document::json->'fingerprint' IS NULL OR json_typeof(u.document::json->'fingerprint') <> 'string'
                OR u.document::json->>'fingerprint' IS DISTINCT FROM e.instance
            LIMIT 1
            SQL, [json_encode($expected, JSON_THROW_ON_ERROR)]);
        if ($bad !== null) {
            throw new DomainException('Reservation match binding or settlement state differs.');
        }
    }

    private function indices(Reservation $reserve, array $row, bool $open): void
    {
        $expected = ReservationIndex::keys($reserve->request);
        $actual = json_decode($row['keys'] ?? '{}', true, 64, JSON_THROW_ON_ERROR);
        // Closed reservations may have ceded some or all claims to later occupants.
        if ($open && count($actual) !== count($expected)) {
            throw new DomainException(self::INDEX);
        }
        foreach ($actual as $key => $claim) {
            if (!in_array($key, $expected, true) || $claim !== ['reservation_id' => $row['id']]) {
                throw new DomainException(self::INDEX);
            }
        }
    }

    private function postings(Reservation $reserve, array $row, bool $open): void
    {
        $ids = $reserve->ledgerEntries;
        if (!array_is_list($ids) || count($ids) !== ($open ? 1 : 2)) {
            throw new DomainException(self::POSTING);
        }
        $this->movement($row['first_entry'], $reserve->request, 'reserve', Bucket::Available, Bucket::Play);
        if (!$open && $reserve->state !== ReservationState::Settled) {
            $kind = $reserve->state === ReservationState::Released ? 'release' : 'expire';
            $this->movement($row['last_entry'], $reserve->request, $kind, Bucket::Play, Bucket::Available);
        }
    }

    private function movement(?string $json, PlayRequest $request, string $kind, Bucket $from, Bucket $to): void
    {
        $entry = json_decode($json ?? '', true, 64)['entry'] ?? [];
        $time = $entry['timestamp'] ?? null;
        if (!is_int($time) || $time < 1
            || !RestoredFields::match(Reservations::movement($request, $from, $to, $kind, $time)->toArray(), $entry)) {
            throw new DomainException(self::POSTING);
        }
    }

    private function accumulate(PlayRequest $request, array &$held): void
    {
        $key = (new AccountKey($request->player, $request->amount->asset))->value;
        try {
            $held[$key] = IntegerMath::add($held[$key] ?? 0, $request->amount->units);
        } catch (OverflowException $error) {
            throw new DomainException(self::BALANCE, previous: $error);
        }
    }

    private function balances(Sql $sql, array $held): void
    {
        $sql->execute(<<<'SQL'
            DECLARE restored_play NO SCROLL CURSOR FOR
            SELECT id, document FROM player_records WHERE kind = 'account'
            AND document::json->>'reserved_play' IS DISTINCT FROM '0'
            SQL);
        while (($rows = $sql->rows('FETCH FORWARD 256 FROM restored_play')) !== []) {
            foreach ($rows as $row) {
                $balance = json_decode($row['document'], true, 64);
                if (!isset($held[$row['id']]) || $held[$row['id']] !== ($balance['reserved_play'] ?? null)) {
                    throw new DomainException(self::BALANCE);
                }
                unset($held[$row['id']]);
            }
        }
        if ($held !== []) {
            throw new DomainException(self::BALANCE);
        }
    }
}
