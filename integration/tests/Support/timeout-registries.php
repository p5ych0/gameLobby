<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use P5ych0\CardGames\Examples\Trainer\TrainerModule;
use P5ych0\CardGames\Games\Durak\DurakModule;
use P5ych0\CardGames\Games\Preferans\PreferansModule;
use P5ych0\CardGames\Games\TwentyOne\TwentyOneModule;
use P5ych0\CardGames\Runtime\ShuffleCatalog;
use P5ych0\CardGames\Runtime\TableRegistryFactory;

return new TableRegistryFactory([
    'trainer' => static fn (ShuffleCatalog $catalog): TrainerModule => new TrainerModule(),
    'durak' => static fn (ShuffleCatalog $catalog): DurakModule => new DurakModule(shufflers: $catalog),
    'durak-transfer' => static fn (ShuffleCatalog $catalog): DurakModule => new DurakModule(transfer: true, shufflers: $catalog),
    'preferans-sochi' => static fn (ShuffleCatalog $catalog): PreferansModule => new PreferansModule(shufflers: $catalog),
    'preferans-leningrad' => static fn (ShuffleCatalog $catalog): PreferansModule => new PreferansModule(leningrad: true, shufflers: $catalog),
    'holdem' => static fn (ShuffleCatalog $catalog): TimeoutModule => new TimeoutModule($catalog),
    'ochko' => static fn (ShuffleCatalog $catalog): TwentyOneModule => new TwentyOneModule(shufflers: $catalog),
    'blackjack' => static fn (ShuffleCatalog $catalog): TwentyOneModule => new TwentyOneModule(blackjack: true, shufflers: $catalog),
], [
    'durak' => [], 'durak-transfer' => [], 'preferans-sochi' => [], 'preferans-leningrad' => [], 'ochko' => [],
    'holdem' => ['dealer' => 'house', 'shuffle' => 'uniform', 'cut' => false],
    'blackjack' => ['shuffle' => 'uniform', 'cut' => false],
]);
