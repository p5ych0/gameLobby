<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tools;

use DomainException;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\RestoredTransferAudit;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use Throwable;

require dirname(__DIR__) . '/vendor/autoload.php';

// Keep writers and dispatchers stopped across both read-only snapshots.
$phase = 'isolation';
try {
    $unit = new PgUnit((new Connection())->open());
    $phase = 'transfers';
    (new RestoredTransferAudit($unit))->verify();
    $phase = 'ledger';
    (new LedgerAudit(new PgPlayerStore($unit)))->verify();
} catch (Throwable $error) {
    // Only the transfer audit has fixed diagnostics without asset IDs or driver details.
    $reason = $phase === 'transfers' && $error instanceof DomainException ? $error->getMessage() : $error::class;
    fwrite(STDERR, "Restore rejected during $phase: $reason\n");
    exit(1);
}
echo "Restored transfers, outbox and ledger verified.\n";
