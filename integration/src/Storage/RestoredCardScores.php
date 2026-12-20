<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use InvalidArgumentException;
use OverflowException;
use P5ych0\CardGames\Table\FundingCodec;
use P5ych0\CardGames\Table\SettlementPlan;
use P5ych0\CardGames\Table\TableMode;
use P5ych0\GameIntegration\Player\CardHistory;
use P5ych0\GamePlayer\History\GameScore;
use TypeError;
use ValueError;

/** One completed match, including when its participants straddle a cursor boundary. */
final class RestoredCardScores
{
    public const string DIFFERENT = 'Card game scores differ from the archived plan.';

    private readonly SettlementPlan $plan;
    private array $scores;
    private array $participants = [];
    private bool $seen = false;

    public function __construct(public readonly string $matchId, string $document,
        private readonly string $room, private readonly string $item, private readonly ?string $lobby)
    {
        $data = json_decode($document, true, 64);
        if (!RestoredCardWork::validScores($data)) {
            throw new DomainException(self::DIFFERENT);
        }
        try {
            $this->plan = (new FundingCodec())->plan($data);
            $this->scores = CardHistory::scores($this->plan);
        } catch (InvalidArgumentException|OverflowException|TypeError|ValueError $error) {
            throw new DomainException(self::DIFFERENT, previous: $error);
        }
        foreach ($this->plan->entries as $entry) {
            if (!$entry->house) {
                $this->participants[$entry->playerId] = $entry->participationId;
            }
        }
    }

    public function check(array $game, ?string $session): void
    {
        $start = $game['start'] ?? null;
        $player = $start['player_id'] ?? null;
        $finish = $game['finish'];
        $match = $this->plan->match;
        if (!is_string($player) || $match->matchId !== $this->matchId || ($start['match_id'] ?? null) !== $match->matchId
            || ($session !== null && $session !== $match->sessionId) || ($start['room_id'] ?? null) !== $this->room
            || ($start['item_id'] ?? null) !== $this->item || ($start['lobby_id'] ?? null) !== $this->lobby
            || ($start['engine']['instance_id'] ?? null) !== $match->tableId || ($start['profile'] ?? null) !== $match->profile
            || ($start['started_at'] ?? null) !== $match->startedAt || ($finish['finished_at'] ?? null) !== $this->plan->completedAt
            || ($finish['outcome'] ?? null) !== $this->plan->outcome || !is_array($finish['scores'] ?? null)) {
            throw new DomainException(self::DIFFERENT);
        }
        if ($this->plan->mode !== TableMode::ScoreOnly && (!isset($this->participants[$player])
            || ($start['participation_id'] ?? null) !== $this->participants[$player])) {
            throw new DomainException(self::DIFFERENT);
        }
        $expected = array_map(static fn (GameScore $score): array => $score->toArray(), $this->scores[$player] ?? []);
        if ($this->components($expected) !== $this->components($finish['scores'])) {
            throw new DomainException(self::DIFFERENT);
        }
        $this->seen = true;
        unset($this->scores[$player], $this->participants[$player]);
    }

    public function finish(): void
    {
        // A score-only plan may not name every seat. Require all named participants and at least one history.
        if (!$this->seen || $this->scores !== [] || $this->participants !== []) {
            throw new DomainException(self::DIFFERENT);
        }
    }

    /** Preserve multiplicity and both integer terms. Order is immaterial and fractions are never reduced. */
    private function components(array $scores): array
    {
        $result = [];
        foreach ($scores as $score) {
            $result[] = json_encode([$score['scope'] ?? null, $score['component'] ?? null,
                $score['numerator'] ?? null, $score['denominator'] ?? null], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        }
        sort($result, SORT_STRING);

        return $result;
    }
}
