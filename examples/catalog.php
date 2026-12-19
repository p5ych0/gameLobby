<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Examples;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Catalog\PlacementView;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;
use RuntimeException;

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

// The private item sorts first but cannot consume a slot in the spectator's page.
$scenario->room('friends', $scenario->policy('friends'));
$scenario->add('private', profile: 'preferans-sochi', room: 'friends');
$scenario->open('friends');
$viewer = AccessContext::spectator();
$first = $scenario->app->views->search($viewer, limit: 2);
$next = $scenario->app->views->search($viewer, after: $first[1]->id, limit: 2);
echo json_encode(array_map(static fn (PlacementView $view): array => $view->toArray(),
    [...$first, ...$next]), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;

// A free-seat search can omit the engine ID. Other filters still apply.
$seated = $scenario->app->views->search($viewer, new ItemFilter(available: true, freeSeats: 1));
if (array_map(static fn (PlacementView $view): string => $view->id->value, $seated) !== ['table-one', 'table-two']) {
    throw new RuntimeException('Unexpected available tables.');
}
