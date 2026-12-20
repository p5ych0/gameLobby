<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use JsonException;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\Funds\ReservationState;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\UniqueClaim;

/** Link each game to the original owner, match and funding records, independently of the statement. */
final readonly class RestoredParticipationAudit
{
    private const string OWNER = 'Game participation has no matching profile or match binding.';
    private const string RESERVE = 'Funded game differs from its reservation.';
    private const string RESULT = 'Funded game differs from its settlement or payout.';
    private const string POSTING = 'Funded game has an invalid journal reference.';

    public function __construct(private PgUnit $unit)
    {
    }

    public function verify(): void
    {
        $this->unit->readSnapshot(function (): void {
            $sql = new Sql($this->unit);
            $sql->execute(<<<'SQL'
                DECLARE restored_participations NO SCROLL CURSOR FOR
                SELECT g.id, g.engine_id, g.instance_id, g.player_id, g.participation_id, g.seat_id, g.role, g.state, g.match_id,
                    CASE WHEN g.document IS JSON OBJECT WITH UNIQUE KEYS THEN g.document END AS game,
                    r.id AS reservation_id, CASE WHEN r.document IS JSON OBJECT WITH UNIQUE KEYS THEN r.document END AS reservation
                FROM player_records g
                LEFT JOIN player_records r ON r.kind = 'reserve' AND r.engine_id = g.engine_id
                    AND r.instance_id = g.instance_id AND r.match_id = g.match_id
                    AND r.participation_id = g.participation_id AND r.player_id = g.player_id
                WHERE g.kind = 'game'
                SQL);
            while (($batch = $sql->rows('FETCH FORWARD 256 FROM restored_participations')) !== []) {
                $this->checkBatch($sql, $batch);
            }
        });
    }

    private function checkBatch(Sql $sql, array $rows): void
    {
        $games = $keys = [];
        $validator = new RestoredGame();
        foreach ($rows as $row) {
            $record = $this->decode($row['game']);
            $id = $row['id'];
            $reserve = $row['reservation_id'];
            $document = $row['reservation'];
            unset($row['id'], $row['game'], $row['reservation_id'], $row['reservation']);
            $validator->verify($id, array_values($row), $record);
            $start = $record['start'];
            $engine = new EngineReference($row['engine_id'], $row['instance_id']);
            $binding = UniqueClaim::key('match-instance', [$engine->engineId, $row['match_id']]);
            $match = $engine->matchKey($row['match_id']);
            $keys['profile'][$row['player_id']] = true;
            $keys['unique'][$binding] = true;
            if ($start['buy_in'] !== null && $record['finish'] !== null) {
                $keys['settlement'][$match] = true;
                foreach ($record['finish']['ledger_entries'] as $entry) {
                    $keys['journal'][$entry] = true;
                }
            }
            $games[] = [$record, $binding, $match, $reserve, $document];
        }
        $links = $this->load($sql, $keys);
        foreach ($games as [$record, $binding, $match, $reserve, $document]) {
            $this->checkOwner($record, $links['profile'][$record['start']['player_id']] ?? [], $links['unique'][$binding] ?? []);
            if ($record['start']['buy_in'] !== null || $reserve !== null) {
                $this->checkReserve($record, $reserve, $document, $links['settlement'][$match] ?? [], $links['journal'] ?? []);
            }
        }
    }

    /** Fetch shared profiles, bindings, settlements and postings once per batch. */
    private function load(Sql $sql, array $keys): array
    {
        $wanted = [];
        foreach ($keys as $kind => $ids) {
            foreach (array_keys($ids) as $id) {
                $wanted[] = ['kind' => $kind, 'id' => (string) $id];
            }
        }
        $rows = $sql->rows(<<<'SQL'
            SELECT kind, id, CASE WHEN document IS JSON OBJECT WITH UNIQUE KEYS THEN document END AS document
            FROM json_to_recordset(?::json) AS wanted(kind text, id text)
            JOIN player_records USING (kind, id)
            SQL, [json_encode($wanted, JSON_THROW_ON_ERROR)]);
        $records = [];
        foreach ($rows as $row) {
            $records[$row['kind']][$row['id']] = $this->decode($row['document']);
        }

        return $records;
    }

    private function checkOwner(array $record, array $profile, array $binding): void
    {
        $start = $record['start'];
        $status = $profile['status'] ?? null;
        if (($profile['id'] ?? null) !== $start['player_id'] || !is_string($status) || ProfileStatus::tryFrom($status) === null
            || ($record['finish'] === null && $status === ProfileStatus::Closed->value)
            || ($binding['scope'] ?? null) !== 'match-instance' || ($binding['fingerprint'] ?? null) !== $start['engine']['instance_id']) {
            throw new DomainException(self::OWNER);
        }
    }

    private function checkReserve(array $game, ?string $id, ?string $document, array $settlement, array $journal): void
    {
        $start = $game['start'];
        $finish = $game['finish'];
        if ($id === null || $document === null || $start['buy_in'] === null) {
            throw new DomainException(self::RESERVE);
        }
        $reserve = $this->decode($document);
        $request = $reserve['request'] ?? null;
        $status = $finish === null ? ReservationState::Active : ReservationState::Settled;
        if (($reserve['state'] ?? null) !== $status->value || ($reserve['match_id'] ?? null) !== $start['match_id']
            || ($request['id'] ?? null) !== $id || ($request['player_id'] ?? null) !== $start['player_id']
            || ($request['participation_id'] ?? null) !== $start['participation_id']
            || !is_array($request['engine'] ?? null) || !RestoredFields::match($start['engine'], $request['engine'])
            || !is_array($request['amount'] ?? null) || !RestoredFields::match($start['buy_in'], $request['amount'])) {
            throw new DomainException(self::RESERVE);
        }
        if ($finish !== null) {
            $this->checkResult($start, $finish, $reserve, $settlement, $journal);
        }
    }

    private function checkResult(array $start, array $finish, array $reserve, array $settlement, array $journal): void
    {
        $result = $settlement['result'] ?? null;
        $entry = $settlement['ledger_entries'][$start['buy_in']['asset_id']] ?? null;
        if (!is_string($entry) || ($result['match_id'] ?? null) !== $start['match_id']
            || !is_array($result['engine'] ?? null) || !RestoredFields::match($start['engine'], $result['engine'])
            || ($result['outcome'] ?? null) !== $finish['outcome'] || ($result['completed_at'] ?? null) !== $finish['finished_at']
            || !is_array($result['payouts'] ?? null)) {
            throw new DomainException(self::RESULT);
        }
        $expected = ['reservation_id' => $reserve['request']['id'], 'player_id' => $start['player_id'],
            'participation_id' => $start['participation_id'], 'initial' => $start['buy_in'],
            'returned' => $finish['returned'], 'role' => $reserve['request']['role'] ?? null];
        foreach ($result['payouts'] as $payout) {
            if (is_array($payout) && RestoredFields::match($expected, $payout)) {
                $this->checkPostings($start, $finish['ledger_entries'], $reserve, $entry, $journal);

                return;
            }
        }

        throw new DomainException(self::RESULT);
    }

    /** A history may include the original hold. The settlement for this asset is mandatory. */
    private function checkPostings(array $start, array $ids, array $reserve, string $settlement, array $journal): void
    {
        if (!in_array($settlement, $ids, true) || !is_array($reserve['ledger_entries'] ?? null)) {
            throw new DomainException(self::POSTING);
        }
        foreach ($ids as $id) {
            $posting = $journal[$id] ?? null;
            $entry = $posting['entry'] ?? null;
            $links = $entry['correlations'] ?? null;
            $final = $id === $settlement;
            if (!in_array($id, $reserve['ledger_entries'], true) || ($entry['id'] ?? null) !== $id
                || ($posting['changes'][$start['player_id']]['player_id'] ?? null) !== $start['player_id']
                || ($entry['asset_id'] ?? null) !== $start['buy_in']['asset_id'] || ($entry['type'] ?? null) !== ($final ? 'settlement' : 'reserve')
                || ($links['engine_id'] ?? null) !== $start['engine']['engine_id'] || ($links['instance_id'] ?? null) !== $start['engine']['instance_id']
                || ($links['match_id'] ?? null) !== ($final ? $start['match_id'] : null)
                || (!$final && ($links['reservation_id'] ?? null) !== $reserve['request']['id'])
                || (!$final && ($links['participation_id'] ?? null) !== $start['participation_id'])) {
                throw new DomainException(self::POSTING);
            }
        }
    }

    private function decode(?string $json): array
    {
        if ($json === null) {
            throw new DomainException('Missing or malformed participation document.');
        }
        try {
            return json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new DomainException('Invalid participation document.', previous: $error);
        }
    }
}
