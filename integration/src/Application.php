<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration;

use Composer\InstalledVersions;
use PDO;
use P5ych0\CardGames\Runtime\TableRegistryFactory;
use P5ych0\GameIntegration\Cards\CardServices;
use P5ych0\GameIntegration\Command\CommandAccess;
use P5ych0\GameIntegration\Command\CommandDispatcher;
use P5ych0\GameIntegration\Command\CommandGateway;
use P5ych0\GameIntegration\Command\Receipts;
use P5ych0\GameIntegration\Command\RoomOperationLocks;
use P5ych0\GameIntegration\Command\SettlementWorker;
use P5ych0\GameIntegration\Engines\DemoEngineStore;
use P5ych0\GameIntegration\Engines\RouletteProvider;
use P5ych0\GameIntegration\Engines\SlotProvider;
use P5ych0\GameIntegration\Player\PlayerServices;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Runtime\Faults;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameLobby\Catalog\LobbyApplication;
use P5ych0\GameLobby\Engine\EngineRegistry;
use P5ych0\GameLobby\Policy\RuleRegistry;
use P5ych0\GameLobby\Storage\CatalogRepository;

/** Instantiate per request/job. A worker may share immutable definitions, never this live unit of work. */
final readonly class Application
{
    public PgUnit $unit;
    public PlayerServices $players;
    public CardServices $cards;
    public LobbyApplication $lobby;
    public CommandGateway $commands;
    public SettlementWorker $settlements;

    public function __construct(PDO $pdo, public Clock $clock = new Clock(), Faults $faults = new Faults(),
        ProviderMode $providerMode = ProviderMode::Success, ?TableRegistryFactory $registries = null)
    {
        $this->unit = new PgUnit($pdo, $faults);
        $catalogue = new PgCatalogStore($this->unit);
        $this->players = new PlayerServices(new PgPlayerStore($this->unit), $clock, $providerMode);
        $rules = RuleRegistry::standard();
        $registries ??= require InstalledVersions::getInstallPath('p5ych0/cardgames').'/config/tables.php';
        $this->cards = new CardServices($this->players, $clock, $rules, $registries);
        $demo = new DemoEngineStore($this->unit);
        $engines = new EngineRegistry($this->cards->provider, new SlotProvider($demo, $rules), new RouletteProvider($demo, $rules));
        $this->lobby = new LobbyApplication($catalogue, $engines, $rules, $clock);
        $this->commands = new CommandGateway($this->unit, $this->players->access,
            new CommandAccess(new CatalogRepository($catalogue), $engines, $clock,
                new RoomOperationLocks(new CatalogRepository($catalogue), $this->cards->runtime, $this->players->store)),
            new Receipts($this->unit), new CommandDispatcher($this->lobby));
        $this->settlements = new SettlementWorker($this->cards->runtime, $this->lobby, $this->players->access);
    }
}
