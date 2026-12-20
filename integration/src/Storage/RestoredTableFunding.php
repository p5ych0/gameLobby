<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use InvalidArgumentException;
use P5ych0\CardGames\Table\FundingAmount;
use P5ych0\CardGames\Table\ReservationRequest;
use P5ych0\GamePlayer\Funds\ParticipationRole;
use P5ych0\GamePlayer\Funds\Reservation;
use TypeError;

/** Compare current seat and bank contracts without resuming sessions or invoking the engine. */
final readonly class RestoredTableFunding
{
    private const string INVALID = 'Table funding differs from its open reservations.';

    public function __construct(private Sql $sql)
    {
    }

    public function verify(): void
    {
        $this->sql->execute(<<<'SQL'
            DECLARE restored_tables NO SCROLL CURSOR FOR
            WITH seats AS (
                SELECT table_id, json_object_agg(seat_number, row_to_json(s)) AS positions FROM table_seats s GROUP BY table_id
            ), funds AS (
                SELECT r.instance_id, json_object_agg(r.id, r.document::json) AS holds,
                    bool_or(r.state = 'active' AND r.role = 'player' AND g.id IS NULL) AS missing_game
                FROM player_records r LEFT JOIN player_records g ON g.kind = 'game' AND g.engine_id = r.engine_id
                    AND g.instance_id = r.instance_id AND g.match_id = r.match_id AND g.player_id = r.player_id
                    AND g.participation_id = r.participation_id
                WHERE r.kind = 'reserve' AND r.engine_id = 'cards' AND r.state IN ('held', 'active')
                GROUP BY r.instance_id
            )
            SELECT t.id, t.match_id, s.positions, f.holds, f.missing_game,
                CASE WHEN t.document IS JSON OBJECT WITH UNIQUE KEYS THEN t.document END AS document
            FROM game_tables t LEFT JOIN seats s ON t.id = s.table_id
            FULL JOIN funds f ON t.id = f.instance_id
            SQL);
        while (($rows = $this->sql->rows('FETCH FORWARD 32 FROM restored_tables')) !== []) {
            foreach ($rows as $row) {
                $this->table($row);
            }
        }
    }

    private function table(array $row): void
    {
        $table = json_decode($row['document'] ?? '', true, 64);
        $holds = json_decode($row['holds'] ?? '{}', true, 64, JSON_THROW_ON_ERROR);
        $positions = json_decode($row['positions'] ?? '{}', true, 64, JSON_THROW_ON_ERROR);
        if ($row['missing_game'] || !is_array($table['seats'] ?? null) || ($table['id'] ?? null) !== $row['id']
            || ($table['match']['context']['match_id'] ?? null) !== $row['match_id']) {
            throw new DomainException(self::INVALID);
        }
        foreach ($table['seats'] as $seat) {
            $number = $seat['number'] ?? throw new DomainException(self::INVALID);
            $position = $positions[$number] ?? throw new DomainException(self::INVALID);
            unset($positions[$number]);
            if ($position['player_id'] !== ($seat['player_id'] ?? null)
                || $position['participation_id'] !== ($seat['participation_id'] ?? null)
                || $position['reservation_id'] !== ($seat['reservation']['request']['id'] ?? null)) {
                throw new DomainException(self::INVALID);
            }
            if (isset($seat['reservation'])) {
                $this->consume($holds, $seat['reservation'], $row['match_id'], (string) $number, $position);
            }
        }
        $house = $table['match']['house_reservation'] ?? null;
        if ($house !== null) {
            $this->consume($holds, $house, $row['match_id'], 'house');
        }
        if ($holds !== [] || $positions !== []) {
            throw new DomainException(self::INVALID);
        }
    }

    private function consume(array &$holds, mixed $item, ?string $match, string $seat, ?array $position = null): void
    {
        $id = $item['request']['id'] ?? null;
        if (!is_string($id) || !isset($holds[$id])) {
            throw new DomainException(self::INVALID);
        }
        $reserve = Reservation::fromArray($holds[$id]);
        unset($holds[$id]);
        $request = $reserve->request;
        if ($request->seatId !== $seat || $match !== $reserve->matchId
            || ($position === null) !== ($request->role === ParticipationRole::House)
            || ($position !== null && ($request->player->value !== $position['player_id']
                || $request->participation->value !== $position['participation_id']))) {
            throw new DomainException(self::INVALID);
        }
        try {
            $expected = new ReservationRequest($id, $request->player->value, $request->engine->instanceId,
                $request->participation->value, $seat,
                new FundingAmount($request->amount->asset->value, $request->amount->units), $request->expiresAt);
        } catch (InvalidArgumentException|TypeError $error) {
            throw new DomainException(self::INVALID, previous: $error);
        }
        if (!RestoredFields::match(['request' => $expected->toArray(), 'match_id' => $match], $item)) {
            throw new DomainException(self::INVALID);
        }
    }
}
