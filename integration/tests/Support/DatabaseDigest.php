<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use PDO;

/** Compare private persistence without placing cards or RNG state in test failure output. */
final readonly class DatabaseDigest
{
    public function __construct(private PDO $pdo)
    {
    }

    public function all(): array
    {
        $digests = [];
        foreach (['integration_guard', 'work_schedule', 'catalog_records', 'room_grants', 'player_records', 'player_history', 'game_tables', 'game_sessions', 'table_seats', 'command_receipts',
            'settlement_jobs', 'demo_engines', 'provider_remote', 'host_claims', 'controller_grants'] as $table) {
            $rows = $this->pdo->query('SELECT row_to_json(record)::text FROM '.$table.' AS record ORDER BY row_to_json(record)::text')->fetchAll(PDO::FETCH_COLUMN);
            $digests[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }

        return $digests;
    }
}
