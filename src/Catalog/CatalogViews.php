<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Access\RoomAccess;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Runtime\Clock;
use P5ych0\GameLobby\Storage\CatalogRepository;

final readonly class CatalogViews
{
    public function __construct(private CatalogRepository $repository, private EngineAccess $engines,
        private Clock $clock, private RoomAccess $access = new RoomAccess())
    {
    }

    public function room(RoomId $id, AccessContext $actor): RoomView
    {
        $room = $this->repository->room($id);
        $this->access->requireView($room, $actor, $this->clock->now());
        $items = array_filter($this->repository->items($id), static fn (RoomItem $item): bool => $item->status !== ItemStatus::Removed);

        return new RoomView($id, $room->lobbyId, $room->name, $room->status, $room->revision, $room->policy, count($items));
    }

    public function rooms(AccessContext $actor, ?LobbyId $lobby = null): array
    {
        $views = [];
        foreach ($this->repository->rooms($lobby) as $room) {
            if ($this->access->visible($room, $actor, $this->clock->now())) {
                $views[] = $this->room($room->id, $actor);
            }
        }

        return $views;
    }

    public function item(ItemId $id, AccessContext $actor): PlacementView
    {
        $item = $this->repository->item($id);
        $room = $this->repository->room($item->roomId);
        $this->access->requireView($room, $actor, $this->clock->now());
        $engine = $this->engines->instance($item)->summary($actor);
        $accepting = $room->status === RoomStatus::Open && $item->status === ItemStatus::Active && $item->accepting && $engine->accepting;

        return new PlacementView($id, $room->id, $item->revision, $item->status, $accepting, $item->terms->spec, $engine);
    }

    public function search(AccessContext $actor, ItemFilter $filter = new ItemFilter()): array
    {
        $result = [];
        foreach ($this->repository->items($filter->room) as $item) {
            $room = $this->repository->room($item->roomId);
            if ($item->status !== ItemStatus::Removed && $this->access->visible($room, $actor, $this->clock->now())) {
                $view = $this->item($item->id, $actor);
                if ($filter->accepts($view)) {
                    $result[] = $view;
                }
            }
        }

        return $result;
    }
}
