<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Player;

use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\GamePlayer\Funds\Reservations;
use P5ych0\GamePlayer\History\BalanceHistory;
use P5ych0\GamePlayer\History\GameHistory;
use P5ych0\GamePlayer\Profile\ProfileRepository;
use P5ych0\GamePlayer\Transfer\PlayerFundsService;
use P5ych0\GamePlayer\Transfer\ProviderRegistry;
use P5ych0\GamePlayer\Transfer\TransferFinalizer;
use P5ych0\GamePlayer\Transfer\TransferWorker;

final readonly class PlayerServices
{
    public ProfileRepository $profiles;
    public Reservations $reserves;
    public PlayerFundsService $funds;
    public TransferWorker $worker;
    public TransferFinalizer $finalizer;
    public GameHistory $games;
    public BalanceHistory $balances;
    public HostAccess $access;
    public DemoProvider $provider;

    public function __construct(public PgPlayerStore $store, Clock $clock, ProviderMode $mode)
    {
        $this->profiles = new ProfileRepository($store);
        $this->reserves = new Reservations($store, $clock);
        $this->provider = new DemoProvider($store->transaction(), $mode);
        $providers = new ProviderRegistry($this->provider);
        $this->funds = new PlayerFundsService($store, $providers, $clock);
        $this->worker = new TransferWorker($store, $providers, $clock);
        $this->finalizer = new TransferFinalizer($store, $providers, $clock);
        $this->games = new GameHistory($store);
        $this->balances = new BalanceHistory($store);
        $this->access = new HostAccess($store);
    }
}
