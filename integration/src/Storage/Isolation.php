<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use PDO;
use RuntimeException;

final readonly class Isolation
{
    public function __construct(private PDO $pdo)
    {
    }

    public function initialize(string $schema): void
    {
        $database = $this->pdo->query('SELECT current_database()')->fetchColumn();
        $tables = $this->pdo->query("SELECT count(*) FROM pg_tables WHERE schemaname = 'public'")->fetchColumn();
        if ($database !== 'gamelobby_test' || (int) $tables !== 0 || getenv('INTEGRATION_RUN') === false) {
            throw new RuntimeException('Baseline initialization requires a new empty isolated test database.');
        }
        $this->pdo->beginTransaction();
        $this->pdo->exec($schema);
        $insert = $this->pdo->prepare('INSERT INTO integration_guard (run_id, database_name) VALUES (?, ?)');
        $insert->execute([getenv('INTEGRATION_RUN'), $database]);
        $this->pdo->commit();
    }

    public function requireCurrent(): void
    {
        $guard = $this->pdo->query('SELECT run_id, database_name FROM integration_guard')->fetch(PDO::FETCH_ASSOC);
        if ($guard === false || $guard['run_id'] !== getenv('INTEGRATION_RUN') || $guard['database_name'] !== 'gamelobby_test'
            || $this->pdo->query('SELECT current_database()')->fetchColumn() !== 'gamelobby_test') {
            throw new RuntimeException('The test database does not belong to this isolated run.');
        }
    }

    public function reset(): void
    {
        $this->requireCurrent();
        $this->pdo->exec('TRUNCATE work_schedule, catalog_records, room_grants, player_records, player_history, command_receipts, settlement_jobs, table_seats,
            game_sessions, game_tables, demo_engines, provider_remote, host_claims, controller_grants RESTART IDENTITY');
        $this->pdo->exec('ALTER SEQUENCE history_sequence RESTART WITH 1');
    }
}
