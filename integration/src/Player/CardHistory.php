<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Player;

use DomainException;
use P5ych0\CardGames\Table\MatchContext;
use P5ych0\CardGames\Table\Seat;
use P5ych0\CardGames\Table\SettlementPlan;
use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\TableMode;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\GameIntegration\Storage\Sql;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\Assets;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\History\GameFinish;
use P5ych0\GamePlayer\History\GameHistory;
use P5ych0\GamePlayer\History\GameHistoryStatus;
use P5ych0\GamePlayer\History\GameScore;
use P5ych0\GamePlayer\History\GameStart;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Storage\RecordKind;

final readonly class CardHistory
{
    private GameHistory $history;
    private Sql $sql;

    public function __construct(private PgPlayerStore $players)
    {
        $this->history = new GameHistory($players);
        $this->sql = new Sql($players->transaction());
    }

    public function begin(Table $table): void
    {
        foreach ($table->match()->roster->seats as $seat) {
            $this->history->start($this->start($table, $seat));
        }
    }

    public static function status(string $outcome): GameHistoryStatus
    {
        return $outcome === 'cancelled' ? GameHistoryStatus::Cancelled : GameHistoryStatus::Completed;
    }

    public function finish(Table $table, SettlementPlan $plan): void
    {
        $entries = [];
        $scores = self::scores($plan);
        foreach ($plan->entries as $entry) {
            if (!$entry->house) {
                $entries[$entry->playerId] = $entry;
            }
        }
        foreach ($table->match()->roster->seats as $seat) {
            $start = $this->start($table, $seat);
            $paid = $plan->mode === TableMode::ProfileReserved;
            $returned = $paid ? new Amount(new AssetId($entries[$seat->playerId]->returned->asset), $entries[$seat->playerId]->returned->units) : null;
            $ledger = $paid ? $this->players->read(RecordKind::Settlement, $start->engine->matchKey($start->matchId))['ledger_entries'] : [];
            $status = self::status($plan->outcome);
            $this->history->finish($start, new GameFinish($plan->completedAt, $plan->outcome, $status, $returned,
                $scores[$seat->playerId] ?? [], array_values($ledger)));
        }
    }

    private function start(Table $table, Seat $seat): GameStart
    {
        $match = $table->match();
        $placement = $this->sql->one("SELECT id, room_id FROM catalog_records WHERE kind = 'item' AND engine_id = 'cards' AND instance_id = ?",
            [$table->id]) ?? throw new DomainException('The table has no catalogue placement.');
        $room = $this->sql->one("SELECT document FROM catalog_records WHERE kind = 'room' AND id = ?", [$placement['room_id']]);
        $roomData = json_decode($room['document'], true, 64, JSON_THROW_ON_ERROR);

        return self::gameStart($match->context, $table->config()->funding->mode, $seat,
            $roomData['lobby'], $placement['room_id'], $placement['id']);
    }

    public static function gameStart(MatchContext $match, TableMode $mode, Seat $seat, string $lobby, string $room, string $item): GameStart
    {
        $buyIn = $mode === TableMode::ProfileReserved ? (new Assets())->whole(new AssetId('CHIP'), $seat->buyIn) : null;

        return new GameStart(new EngineReference('cards', $match->tableId), $match->matchId, $match->profile,
            new PlayerId($seat->playerId), new ParticipationId($seat->participationId), $match->startedAt, $buyIn, $lobby, $room, $item);
    }

    /** @return array<array-key, list<GameScore>> Exact components grouped by participant. */
    public static function scores(SettlementPlan $plan): array
    {
        $scores = [];
        foreach ($plan->scores as $score) {
            $scores[$score->playerId] ??= [];
            foreach ($score->components as $name => $value) {
                $scores[$score->playerId][] = new GameScore($score->scope, $name, $value->numerator, $value->denominator);
            }
        }

        return $scores;
    }
}
