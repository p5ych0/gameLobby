<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\TableAccess;
use P5ych0\CardGames\Table\TableActor;
use P5ych0\CardGames\Table\TableProjection;
use P5ych0\CardGames\Table\TableService;
use P5ych0\CardGames\Table\TableView;
use P5ych0\GameIntegration\Runtime\Clock;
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
        public CardHistory $history, public SettlementJobs $jobs, public RosterAccess $rosterAccess, public Clock $clock,
        public CardView $views = new CardView())
    {
    }

    public function view(Table $table, TableActor $actor): TableView
    {
        (new TableAccess())->requireView($table, $actor, $this->clock->now());

        return (new TableProjection($this->clock, $this->rosterAccess->canStart(...), $this->rosterAccess->canPrepare(...)))->view($table, $actor);
    }
}
