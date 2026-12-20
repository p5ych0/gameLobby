<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tools;

use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use Throwable;

require dirname(__DIR__) . '/vendor/autoload.php';

// Keep writers and dispatchers stopped across all read-only snapshots.
$phase = 'isolation';
try {
    $unit = new PgUnit((new Connection())->open());
    foreach ((new RestoredDatabaseAudit($unit))->stages() as $phase => $check) {
        $check->verify();
    }
} catch (Throwable $error) {
    // Diagnostics must not contain account IDs, provider details or raw database errors.
    fwrite(STDERR, "Restore rejected during $phase: " . $error::class . "\n");
    exit(1);
}
echo "Restored sequence, transfers, outbox, provider claims, history, reservations, participations, tables, sessions, schedules, catalogue, owners, card history and ledger verified.\n";
