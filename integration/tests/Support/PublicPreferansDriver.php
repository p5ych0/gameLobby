<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameLobby\Identity\ItemId;
use RuntimeException;

/** Uses only each authenticated player's advertised legal actions, never a private checkpoint. */
final readonly class PublicPreferansDriver
{
    public function __construct(private Scenario $scenario, private array $players)
    {
    }

    public function finish(string $id): string
    {
        for ($step = 0; $step < 150; ++$step) {
            foreach ($this->players as $actor) {
                $view = $this->scenario->app->lobby->views->item(new ItemId($id), $this->scenario->app->players->access->current($actor));
                if ($view->engine->data['status'] === 'settling') {
                    return $view->engine->data['match_id'];
                }
                $command = $this->choose($view->engine->data['game']['actions']);
                if ($command !== null) {
                    $this->scenario->act($id, $actor, 'act', $command);
                    continue 2;
                }
            }
            throw new RuntimeException('No advertised Preferans action can advance the fixture.');
        }

        throw new RuntimeException('Preferans did not finish within a complete single-hand allowance.');
    }

    private function choose(array $actions): ?array
    {
        $indexed = array_column($actions, null, 'id');
        foreach (['shuffle', 'keep-shuffle', 'cut', 'deal', 'pass', 'play'] as $id) {
            if (!isset($indexed[$id])) {
                continue;
            }
            $fields = array_column($indexed[$id]['fields'], null, 'name');
            $args = match ($id) {
                'shuffle' => ['type' => 'uniform'], 'cut' => ['count' => 4],
                'play' => ['card' => (string) array_key_first($fields['card']['choices'])],
                default => [],
            };

            return ['action' => $id, 'arguments' => $args];
        }

        return null;
    }
}
