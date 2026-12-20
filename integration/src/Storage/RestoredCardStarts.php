<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use InvalidArgumentException;
use OverflowException;
use P5ych0\CardGames\Table\FundingCodec;
use P5ych0\CardGames\Table\TableCodec;
use P5ych0\CardGames\Table\TableMode;
use P5ych0\GameIntegration\Player\CardHistory;
use TypeError;
use ValueError;

/** Settlement finishes the exact participation recorded at start, even in a game without stakes. */
final readonly class RestoredCardStarts
{
    private const string INVALID = 'Current card game differs from its table or placement.';

    public function __construct(private TableCodec $codec)
    {
    }

    public function verify(Sql $sql, array $active): void
    {
        if ($active === []) {
            return;
        }
        $expected = [];
        foreach ($active as [$row, $table, $lobby]) {
            $this->participants($expected, $row, $table, $lobby);
        }
        $markers = implode(',', array_fill(0, count($active), '?'));
        $games = $sql->rows("SELECT id, document FROM player_records
            WHERE kind = 'game' AND engine_id = 'cards' AND match_id IN ($markers)", array_keys($active));
        foreach ($games as $game) {
            $record = json_decode($game['document'], true, 64);
            // GameHistory::finish checks the original array including field order.
            if (!isset($expected[$game['id']]) || ($record['start'] ?? null) !== $expected[$game['id']]
                || !array_key_exists('finish', $record) || $record['finish'] !== null) {
                throw new DomainException(self::INVALID);
            }
            unset($expected[$game['id']]);
        }
        if ($expected !== []) {
            throw new DomainException(self::INVALID);
        }
    }

    private function participants(array &$expected, array $row, array $table, string $lobby): void
    {
        $seats = $table['match']['seats'] ?? null;
        if (!is_array($seats) || $seats === []) {
            throw new DomainException(self::INVALID);
        }
        try {
            $match = (new FundingCodec())->context($table['match']['context'] ?? null);
            $mode = TableMode::from($table['config']['funding']['mode'] ?? null);
            foreach ($seats as $seat) {
                $start = CardHistory::gameStart($match, $mode, $this->codec->seat($seat), $lobby, $row['room'], $row['item']);
                $expected[$start->key()] = $start->toArray();
            }
        } catch (InvalidArgumentException|OverflowException|TypeError|ValueError $error) {
            throw new DomainException(self::INVALID, previous: $error);
        }
    }
}
