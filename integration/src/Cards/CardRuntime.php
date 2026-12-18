<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use P5ych0\CardGames\Table\TableService;
use P5ych0\GameIntegration\Command\SettlementJobs;
use P5ych0\GameIntegration\Player\CardHistory;
use P5ych0\GameIntegration\Player\CardLocks;
use P5ych0\GameIntegration\Player\RosterAccess;
use P5ych0\GameIntegration\Storage\PgTableStore;
use P5ych0\GameIntegration\Storage\PgUnit;

/** Shared within one request only; no actor, table aggregate or game session is retained. */
final readonly class CardRuntime
{
    public function __construct(public PgUnit $unit, public TableService $tables, public PgTableStore $store,
        public CardConfiguration $configuration, public CardActor $actors, public CardLocks $locks,
        public CardHistory $history, public SettlementJobs $jobs, public RosterAccess $rosterAccess, public CardView $views = new CardView())
    {
    }
}
