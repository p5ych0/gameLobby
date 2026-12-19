<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\WorkSchedule;

require getcwd().'/vendor/autoload.php';
$db = (new Connection())->open();
$db->exec("SET application_name='work-lease-wait'");
$queue = new WorkSchedule(new PgUnit($db));
$work = ['kind' => 'maintenance', 'subject' => 'lock-wait', 'lease' => 'original-token'];
$started = match ($argv[1]) {
    'start' => $queue->start($work),
    'checked' => $queue->checked($work, time()),
    'failed' => $queue->failed($work),
};
echo json_encode(['started' => $started], JSON_THROW_ON_ERROR);
