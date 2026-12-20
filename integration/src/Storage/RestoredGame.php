<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use InvalidArgumentException;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\History\GameFinish;
use P5ych0\GamePlayer\History\GameHistoryStatus;
use P5ych0\GamePlayer\History\GameScore;
use P5ych0\GamePlayer\History\GameStart;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Storage\RecordKind;
use TypeError;
use ValueError;

/** Reconstruct the typed participation before comparing its owner-visible projection. */
final readonly class RestoredGame
{
    public function verify(string $id, array $metadata, array $record): void
    {
        try {
            $start = $this->start($record['start'] ?? null);
            $finish = isset($record['finish']) ? $this->finish($record['finish']) : null;
        } catch (InvalidArgumentException|TypeError|ValueError $error) {
            throw new DomainException('Invalid restored game history record.', previous: $error);
        }
        $finish?->requireMatches($start);
        $sequence = $record['sequence'] ?? null;
        $expected = ['sequence' => $sequence, 'start' => $start->toArray(), 'finish' => $finish?->toArray()];
        if (!is_int($sequence) || $sequence < 1 || !RestoredFields::match($expected, $record)) {
            throw new DomainException('Invalid restored game history record.');
        }
        if ($id !== $start->key() || $metadata !== (new PlayerMetadata())->fields(RecordKind::Game, $expected)) {
            throw new DomainException('Invalid restored game key or metadata.');
        }
    }

    private function start(array $data): GameStart
    {
        $engine = $data['engine'] ?? [];

        return new GameStart(
            new EngineReference($engine['engine_id'] ?? null, $engine['instance_id'] ?? null),
            $data['match_id'] ?? null,
            $data['profile'] ?? null,
            new PlayerId($data['player_id'] ?? null),
            new ParticipationId($data['participation_id'] ?? null),
            $data['started_at'] ?? null,
            isset($data['buy_in']) ? Amount::fromArray($data['buy_in']) : null,
            $data['lobby_id'] ?? null,
            $data['room_id'] ?? null,
            $data['item_id'] ?? null,
        );
    }

    private function finish(array $data): GameFinish
    {
        $entries = $data['ledger_entries'] ?? null;
        if (!is_array($entries) || !array_all($entries, static fn (mixed $entry): bool => is_string($entry))) {
            throw new DomainException('Invalid restored game history record.');
        }
        $scores = array_map(static fn (array $score): GameScore => new GameScore(
            $score['scope'] ?? null,
            $score['component'] ?? null,
            $score['numerator'] ?? null,
            $score['denominator'] ?? null,
        ), $data['scores'] ?? null);

        return new GameFinish(
            $data['finished_at'] ?? null,
            $data['outcome'] ?? null,
            GameHistoryStatus::from($data['status'] ?? null),
            isset($data['returned']) ? Amount::fromArray($data['returned']) : null,
            $scores,
            $entries,
        );
    }
}
