<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use P5ych0\CardGames\Table\TableView;
use P5ych0\GameLobby\Engine\ActionList;

/** Personal decisions for one table read, never retained across calls. */
final readonly class CardOffer
{
    public function __construct(
        public TableView $view,
        public ActionList $actions,
        public bool $starterAvailable,
        public bool $profileActive,
        public ?array $deficit = null,
    ) {
    }
}
