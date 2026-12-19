<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use P5ych0\GamePlayer\Storage\RecordKind;

final readonly class PlayerMetadata
{
    public function fields(RecordKind $kind, array $data): array
    {
        $row = match ($kind) {
            RecordKind::Reserve, RecordKind::Transfer => $data['request'],
            RecordKind::Account => $data,
            RecordKind::Settlement => $data['result'],
            RecordKind::Game => $data['start'],
            default => [],
        };

        return [$row['engine']['engine_id'] ?? null, $row['engine']['instance_id'] ?? null,
            $row['player_id'] ?? null, $row['participation_id'] ?? null, $row['seat_id'] ?? null, $row['role'] ?? null,
            $kind === RecordKind::Transfer ? $data['status'] : ($data['state'] ?? null), $row['match_id'] ?? $data['match_id'] ?? null];
    }
}
