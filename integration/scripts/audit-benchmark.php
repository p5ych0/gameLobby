<?php

declare(strict_types=1);

use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\Bucket;
use P5ych0\GamePlayer\Funds\JournalEntry;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Funds\LedgerLine;
use P5ych0\GamePlayer\Funds\LedgerProjection;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;

require dirname(__DIR__) . '/vendor/autoload.php';
$pdo = (new Connection())->open();
$unit = new PgUnit($pdo);
$store = new PgPlayerStore($unit);
$sizes = !method_exists(LedgerProjection::class, 'applyInPlace') ? [1000] : [1000, 10000, 100000];
foreach ($sizes as $size) {
    $pdo->exec('TRUNCATE player_history, player_records');
    $unit->run(function () use ($pdo, $size): void {
        $insert = $pdo->prepare("INSERT INTO player_records (kind, id, document) VALUES ('journal', ?, ?)");
        for ($i = 0; $i < $size; ++$i) {
            $entry = new JournalEntry(new OperationId('entry-' . $i), new AssetId('CHIP'), 'top-up', 2000000000,
                [new LedgerLine(null, Bucket::Control, -1), new LedgerLine(new PlayerId('player-' . $i), Bucket::Available, 1)]);
            $insert->execute([$entry->id->value, json_encode(['sequence' => $i + 1, 'entry' => $entry->toArray(),
                'fingerprint' => $entry->fingerprint(), 'changes' => []], JSON_THROW_ON_ERROR)]);
        }
    });
    memory_reset_peak_usage();
    $start = hrtime(true);
    $accounts = (new LedgerAudit($store))->rebuild();
    echo json_encode(['size' => $size, 'seconds' => (hrtime(true) - $start) / 1e9,
        'peak_bytes' => memory_get_peak_usage(true), 'accounts' => count($accounts),
        'hash' => hash('sha256', json_encode($accounts, JSON_THROW_ON_ERROR))], JSON_THROW_ON_ERROR) . PHP_EOL;
    unset($accounts);
}
