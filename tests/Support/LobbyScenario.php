<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests\Support;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\LobbyApplication;
use P5ych0\GameLobby\Catalog\PlacementView;
use P5ych0\GameLobby\Catalog\RoomView;
use P5ych0\GameLobby\Engine\AuthorizedCommand;
use P5ych0\GameLobby\Engine\EngineRegistry;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Policy\RuleRegistry;
use P5ych0\GameLobby\Storage\MemoryStore;

final readonly class LobbyScenario
{
    public MemoryStore $store;
    public EngineRecords $records;
    public CardProvider $cards;
    public SlotProvider $slot;
    public RouletteProvider $roulette;
    public EngineRegistry $registry;
    public RuleRegistry $rules;
    public LobbyApplication $app;
    public AccessContext $owner;
    public TestClock $clock;

    public function __construct()
    {
        $this->store = new MemoryStore();
        $this->records = new EngineRecords($this->store->transaction());
        $this->rules = RuleRegistry::standard(new ClubMembershipRule());
        $this->cards = new CardProvider($this->records, $this->rules);
        $this->slot = new SlotProvider($this->records, $this->rules);
        $this->roulette = new RouletteProvider($this->records, $this->rules);
        $this->registry = new EngineRegistry($this->cards, $this->slot, $this->roulette);
        $this->clock = new TestClock();
        $this->app = new LobbyApplication($this->store, $this->registry, $this->rules, $this->clock);
        $this->owner = AccessContext::verified('owner-uuid', 'browser-owner', true, ['clubs' => ['chess']]);
        $this->app->rooms->createLobby(new LobbyId('lobby-1'), 'Games', $this->owner);
        $this->room('mixed', $this->policy('mixed'));
    }

    public function policy(string $name): RoomPolicy
    {
        $data = json_decode(file_get_contents(__DIR__.'/../../examples/'.$name.'.json'), true, 64, JSON_THROW_ON_ERROR);

        return $this->app->policies->parse($data);
    }

    public function room(string $id, RoomPolicy $policy): RoomView
    {
        return $this->app->rooms->create(new RoomId($id), new LobbyId('lobby-1'), $id, $policy, $this->owner);
    }

    public function add(string $id, string $engine = 'cards', string $profile = 'holdem', array $fields = [], string $room = 'mixed'): PlacementView
    {
        $view = $this->app->views->room(new RoomId($room), $this->owner);

        return $this->app->items->add($view->id, $view->revision, new ItemId($id), new InstanceId('instance-'.$id),
            new ItemSpec($engine, $profile, $fields), $this->owner);
    }

    public function open(string $room = 'mixed'): RoomView
    {
        $view = $this->app->views->room(new RoomId($room), $this->owner);

        return $this->app->rooms->open($view->id, $view->revision, $this->owner);
    }

    public function act(string $id, string $action, AccessContext $actor, array $args = []): PlacementView
    {
        $view = $this->app->views->item(new ItemId($id), $actor);

        return $this->app->commands->execute($view->id, $view->revision, new AuthorizedCommand('command-'.$view->revision,
            $view->engine->id, $actor, $action, $view->engine->revision, $args));
    }
}
