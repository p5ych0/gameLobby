<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Examples;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GamePlayer\Funds\LedgerAudit;

require dirname(__DIR__).'/vendor/autoload.php';

$app = new Application((new Connection())->open());
$scenario = new Scenario($app);
$scenario->seed();
$scenario->add();
$scenario->open();
$started = $scenario->start();
$reserved = [$scenario->balance($scenario->first)->toArray(), $scenario->balance($scenario->second)->toArray()];
$fold = $scenario->envelope('holdem-one', $scenario->first, 'act', ['action' => 'fold', 'arguments' => []], 'last-action');
$terminal = $app->commands->execute($scenario->first, $fold);
$matchId = $terminal['engine']['data']['match_id'];
$settled = $app->settlements->run($matchId);
$app->commands->execute($scenario->first, $fold);
$app->settlements->run($matchId);
$withdrawal = $scenario->withdraw($scenario->first, 100, 'withdraw-one');
$app->players->worker->dispatch($withdrawal->id);
$app->players->worker->dispatch($withdrawal->id);
(new LedgerAudit($app->players->store))->verify();
echo json_encode(['mapping' => $started['engine']['data']['mapping'], 'afterBuyIn' => $reserved, 'settlement' => $settled,
    'finalBalances' => [$scenario->balance($scenario->first)->toArray(), $scenario->balance($scenario->second)->toArray()]],
    JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
