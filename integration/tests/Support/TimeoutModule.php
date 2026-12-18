<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use P5ych0\CardGames\Game\Game;
use P5ych0\CardGames\Game\GameDefinition;
use P5ych0\CardGames\Game\GameModule;
use P5ych0\CardGames\Game\GameSetup;
use P5ych0\CardGames\Game\SetupNormalizer;
use P5ych0\CardGames\Games\Holdem\HoldemModule;
use P5ych0\CardGames\Runtime\GameServices;
use P5ych0\CardGames\Runtime\ShuffleCatalog;

final readonly class TimeoutModule implements GameModule, SetupNormalizer
{
    private HoldemModule $module;

    public function __construct(ShuffleCatalog $catalog)
    {
        $this->module = new HoldemModule($catalog);
    }

    public function definition(): GameDefinition
    {
        return $this->module->definition();
    }

    public function validateSetup(GameSetup $setup): void
    {
        $this->module->validateSetup($setup);
    }

    public function normalizeSetup(GameSetup $setup, bool $defaults): GameSetup
    {
        return $this->module->normalizeSetup($setup, $defaults);
    }

    public function start(GameSetup $setup, GameServices $services): Game
    {
        return new TimeoutGame($this->module->start($setup, $services));
    }

    public function restore(GameSetup $setup, array $state, GameServices $services): Game
    {
        return new TimeoutGame($this->module->restore($setup, $state, $services));
    }
}
