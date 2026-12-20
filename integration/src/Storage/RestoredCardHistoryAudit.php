<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use P5ych0\GameIntegration\Player\CardHistory;

/** Check the reverse links after validating the underlying reservations, payouts and projections. */
final readonly class RestoredCardHistoryAudit
{
    private const string MISSING = 'Settled card participation has no matching game history.';
    private const string STATUS = 'Card game status differs from its outcome.';
    private const string SESSION = 'Retained card session differs from the archived plan.';

    private const string PARTICIPATIONS = <<<'SQL'
        DECLARE restored_card_history NO SCROLL CURSOR FOR
        WITH payouts AS (
            SELECT s.instance_id, s.match_id, p->>'reservation_id' AS reservation_id,
                p->>'participation_id' AS participation_id, p->>'player_id' AS player_id,
                s.document::json #>> '{result,outcome}' AS outcome
            FROM player_records s CROSS JOIN LATERAL json_array_elements(s.document::json #> '{result,payouts}') p
            WHERE s.kind = 'settlement' AND s.engine_id = 'cards' AND p->>'role' = 'player'
        ), settled AS (
            SELECT id AS reservation_id, instance_id, match_id, participation_id, player_id
            FROM player_records WHERE kind = 'reserve' AND engine_id = 'cards' AND role = 'player' AND state = 'settled'
        ), games AS (
            SELECT id, instance_id, match_id, participation_id, player_id, document
            FROM player_records WHERE kind = 'game' AND engine_id = 'cards'
        )
        SELECT r.reservation_id AS reserve, p.reservation_id AS payout, p.outcome, g.document, h.event_type,
            COALESCE(g.match_id, r.match_id, p.match_id) COLLATE "C" AS match_key, false AS archived,
            s.id IS NOT NULL AS hosted, NULL AS room_id, NULL AS item_id, NULL AS lobby_id, false AS session_conflict
        FROM settled r FULL JOIN payouts p USING (reservation_id, instance_id, match_id, participation_id, player_id)
        FULL JOIN games g USING (instance_id, match_id, participation_id, player_id)
        LEFT JOIN game_sessions s ON s.match_id = g.match_id AND s.table_id = g.instance_id
        -- The game key includes the raw match ID. RestoredHistoryAudit checks the encoded history filters.
        LEFT JOIN player_history h ON h.kind = 'game' AND h.id = g.id AND h.player_id = g.player_id
            AND h.engine_id = 'cards'
        -- Stream each validated plan once, even if all its player records disappeared.
        UNION ALL
        SELECT NULL, NULL, NULL, j.plan, NULL, j.match_id, true, true, j.room_id, j.item_id, c.document::json->>'lobby',
            by_match.id IS DISTINCT FROM by_session.id OR (by_match.id IS NOT NULL AND by_match.table_id <> j.table_id)
        FROM settlement_jobs j LEFT JOIN catalog_records c ON c.kind = 'room' AND c.id = j.room_id
        -- Each key is unique. Both misses allow pruning. Otherwise they must find one row on the archived table.
        LEFT JOIN game_sessions by_match ON by_match.match_id = j.match_id
        LEFT JOIN game_sessions by_session ON by_session.id =
            CASE WHEN j.plan IS JSON OBJECT THEN j.plan::json #>> '{match,session_id}' END
        WHERE j.complete
        ORDER BY match_key, archived DESC
        SQL;

    public function __construct(private PgUnit $unit)
    {
    }

    public function verify(): void
    {
        $this->unit->readSnapshot(function (): void {
            $sql = new Sql($this->unit);
            $sql->execute(self::PARTICIPATIONS);
            $archive = null;
            while (($rows = $sql->rows('FETCH FORWARD 256 FROM restored_card_history')) !== []) {
                foreach ($rows as $row) {
                    if ($archive !== null && $row['match_key'] !== $archive->matchId) {
                        $archive->finish();
                        $archive = null;
                    }
                    if ($row['archived']) {
                        $archive = new RestoredCardScores($row['match_key'], $row['document'],
                            $row['room_id'], $row['item_id'], $row['lobby_id']);
                        if ($row['session_conflict']) {
                            throw new DomainException(self::SESSION);
                        }
                    } else {
                        $game = $this->check($row);
                        // A retained session identifies the hosted match even if both copies of its plan were lost.
                        if ($archive === null && $row['hosted'] && $game['finish'] !== null) {
                            throw new DomainException(RestoredCardScores::DIFFERENT);
                        }
                        $archive?->check($game);
                    }
                }
            }
            $archive?->finish();
        });
    }

    private function check(array $row): array
    {
        $game = json_decode($row['document'] ?? '', true, 64);
        $finish = $game['finish'] ?? null;
        $paid = $finish !== null && isset($game['start']['buy_in']);
        if ($row['event_type'] === null || !is_array($game) || !array_key_exists('finish', $game)
            || $paid !== ($row['reserve'] !== null) || $paid !== ($row['payout'] !== null)) {
            throw new DomainException(self::MISSING);
        }
        if ($finish === null) {
            return $game;
        }
        $outcome = $paid ? $row['outcome'] : ($finish['outcome'] ?? null);
        if (!is_string($outcome) || ($finish['outcome'] ?? null) !== $outcome
            || ($finish['status'] ?? null) !== CardHistory::status($outcome)->value || $row['event_type'] !== $finish['status']) {
            throw new DomainException(self::STATUS);
        }

        return $game;
    }
}
