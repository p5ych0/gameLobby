<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Connection;
use RuntimeException;
use Throwable;

require dirname(__DIR__, 2).'/vendor/autoload.php';

try {
    $task = json_decode(trim(fgets(STDIN)), true, 64, JSON_THROW_ON_ERROR);
    $pdo = (new Connection())->open();
    $app = new Application($pdo, new Clock($task['time'] ?? 2000000000));
    echo json_encode(['ready' => true, 'process' => getmypid(), 'connection' => (int) $pdo->query('SELECT pg_backend_pid()')->fetchColumn()], JSON_THROW_ON_ERROR).PHP_EOL;
    flush();
    if (trim(fgets(STDIN)) !== 'go') {
        throw new RuntimeException('The concurrency barrier was not released.');
    }
    (new RaceTask($app))->execute($task);
    echo json_encode(['ok' => true], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    echo json_encode(['ok' => false, 'type' => $error::class, 'code' => $error->getCode()], JSON_THROW_ON_ERROR).PHP_EOL;
}
