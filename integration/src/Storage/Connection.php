<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use PDO;
use RuntimeException;

final readonly class Connection
{
    public function open(): PDO
    {
        $dsn = getenv('INTEGRATION_DSN');
        if ($dsn !== 'pgsql:host=postgres;port=5432;dbname=gamelobby_test' || getenv('INTEGRATION_RUN') === false) {
            throw new RuntimeException('Only the isolated Compose PostgreSQL service is accepted.');
        }

        return PDO::connect($dsn, getenv('INTEGRATION_USER'), getenv('INTEGRATION_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => false]);
    }
}
