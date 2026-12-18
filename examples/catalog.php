<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Examples;

use P5ych0\GameLobby\Catalog\PlacementView;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;

require dirname(__DIR__).'/vendor/autoload.php';

// Development-only contract fixtures; no card library or payment provider is loaded.
$scenario = new LobbyScenario();
$scenario->add('table-one');
$scenario->add('table-two');
$scenario->add('slot-one', 'slot', 'classic');
$scenario->add('wheel-one', 'roulette', 'european');
$scenario->open();
$scenario->act('slot-one', 'spin', $scenario->owner, ['stake' => 2]);
$scenario->act('wheel-one', 'bet', $scenario->owner, ['stake' => 10, 'pocket' => 8]);
$scenario->act('slot-one', 'collect', $scenario->owner);
$scenario->act('wheel-one', 'resolve', $scenario->owner);

echo json_encode(array_map(static fn (PlacementView $view): array => $view->toArray(),
    $scenario->app->views->search($scenario->owner)), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
