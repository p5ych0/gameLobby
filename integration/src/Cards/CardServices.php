<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use P5ych0\CardGames\Runtime\TableRegistryFactory;
use P5ych0\CardGames\Table\TableCodec;
use P5ych0\CardGames\Table\TableRules;
use P5ych0\CardGames\Table\TableService;
use P5ych0\GameIntegration\Command\SettlementJobs;
use P5ych0\GameIntegration\Player\CardAdmission;
use P5ych0\GameIntegration\Player\CardFunding;
use P5ych0\GameIntegration\Player\CardHistory;
use P5ych0\GameIntegration\Player\CardLocks;
use P5ych0\GameIntegration\Player\PlayerServices;
use P5ych0\GameIntegration\Player\ProfilePolicy;
use P5ych0\GameIntegration\Player\RosterAccess;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\PgTableStore;
use P5ych0\GameLobby\Policy\RuleRegistry;

final readonly class CardServices
{
    public CardRuntime $runtime;
    public CardGamesProvider $provider;
    public CardFunding $funding;

    public function __construct(PlayerServices $players, Clock $clock, RuleRegistry $rules, TableRegistryFactory $registries)
    {
        $unit = $players->store->transaction();
        $schema = new CardSchema($registries);
        $tableRules = new TableRules($registries);
        $store = new PgTableStore($unit, new TableCodec($tableRules));
        $this->funding = new CardFunding($players->store, $clock);
        $policy = new ProfilePolicy($players->profiles, $players->access, $rules);
        $locks = new CardLocks($players->store);
        $roster = new RosterAccess($store, $players->access, $clock, $locks, $this->funding,
            new CardAdmission($players->store));
        $tables = new TableService($store, $tableRules, $clock, reservations: $this->funding, policy: $policy,
            canStart: $roster->canStart(...), canPrepare: $roster->canPrepare(...));
        $this->runtime = new CardRuntime($unit, $tables, $store, new CardConfiguration($schema, $tableRules),
            new CardActor($players->profiles), $locks, new CardHistory($players->store), new SettlementJobs($unit),
            $roster, $clock);
        $this->provider = new CardGamesProvider($this->runtime, $schema, $rules);
    }
}
