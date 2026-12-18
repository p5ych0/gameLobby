<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use P5ych0\GameLobby\Engine\EngineRegistry;
use P5ych0\GameLobby\Policy\PolicyParser;
use P5ych0\GameLobby\Policy\PolicyValidator;
use P5ych0\GameLobby\Policy\RuleRegistry;
use P5ych0\GameLobby\Runtime\Clock;
use P5ych0\GameLobby\Runtime\SystemClock;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameLobby\Storage\CatalogStore;

/** Explicit composition root; each request/job supplies its own transaction and adapters. */
final readonly class LobbyApplication
{
    public CatalogViews $views;
    public RoomManager $rooms;
    public ItemManager $items;
    public ItemCommands $commands;
    public PolicyParser $policies;

    public function __construct(CatalogStore $store, EngineRegistry $registry, RuleRegistry $rules, Clock $clock = new SystemClock())
    {
        $repository = new CatalogRepository($store);
        $engines = new EngineAccess($registry, $store->transaction(), $rules);
        $lifecycle = new ItemLifecycle($repository, $engines);
        $this->views = new CatalogViews($repository, $engines, $clock);
        $this->rooms = new RoomManager($repository, new PolicyValidator($registry, $rules), $rules, $lifecycle, $this->views, $clock);
        $this->items = new ItemManager($repository, $engines, $rules, $lifecycle, $this->views);
        $this->commands = new ItemCommands($repository, $engines, $rules, $lifecycle, $this->views, $clock);
        $this->policies = new PolicyParser($registry, $rules);
    }
}
