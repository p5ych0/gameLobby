<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tools;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Connection;
use RuntimeException;

require dirname(__DIR__).'/vendor/autoload.php';

// The benchmark starts one independent client. Each command owns a fresh request context.
if (trim((string) fgets(STDIN)) !== 'start') {
    throw new RuntimeException('The benchmark did not start the writer.');
}
stream_set_blocking(STDIN, false);
$updates = 0;
$start = hrtime(true);
do {
    $client = new Scenario(new Application((new Connection())->open(), new Clock(2000000000)));
    $spin = $updates % 2 === 0;
    $client->act('i000002', $client->second, $spin ? 'spin' : 'collect', $spin ? ['stake' => 2] : []);
    ++$updates;
    if ($updates === 1) {
        echo 'ready'.PHP_EOL;
        fflush(STDOUT);
    }
    if (hrtime(true) - $start > 60000000000) {
        throw new RuntimeException('Concurrent reader timed out.');
    }
} while (!feof(STDIN) && fgets(STDIN) === false);
echo $updates.PHP_EOL;
