<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use DomainException;
use InvalidArgumentException;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Engine\ItemView;
use P5ych0\GameLobby\Engine\PublicListings;
use P5ych0\GameLobby\Access\RoomAccess;
use P5ych0\GameLobby\Access\RoomAudience;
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

        return $this->roomViews([$room])[0];
    }

    private function roomViews(array $rooms): array
    {
        $ids = array_map(static fn (Room $room): string => $room->id->value, $rooms);
        $counts = $this->repository->store->itemCounts($ids);

        return array_map(static fn (Room $room): RoomView => new RoomView($room->id, $room->lobbyId, $room->name,
            $room->status, $room->revision, $room->policy, $counts[$room->id->value]), $rooms);
    }

    public function rooms(AccessContext $actor, ?LobbyId $lobby = null, ?RoomId $after = null, int $limit = 20): array
    {
        $this->requireLimit($limit);
        $visible = [];
        do {
            $rooms = $this->repository->rooms($lobby, $after, $limit, new RoomAudience($actor, $this->clock->now()));
            foreach ($rooms as $room) {
                $after = $room->id;
                if ($this->access->visible($room, $actor, $this->clock->now())) {
                    $visible[] = $room;
                    if (count($visible) === $limit) {
                        return $this->roomViews($visible);
                    }
                }
            }
        } while (count($rooms) === $limit);

        return $this->roomViews($visible);
    }

    public function item(ItemId $id, AccessContext $actor): PlacementView
    {
        return $this->repository->projectItem($id, function (RoomItem $item, Room $room) use ($actor): PlacementView {
            $instance = $this->engines->instance($item);
            $scope = $this->access->scope($room, $item, $actor, $this->clock->now(), $instance);
            $engine = $scope?->view ?? $instance->summary($actor);

            return $this->placement($room, $item, $engine);
        });
    }

    private function placement(Room $room, RoomItem $item, ItemView $engine): PlacementView
    {
        $accepting = $item->status->admits($room->status, $item->accepting) && $engine->accepting;

        return new PlacementView($item->id, $room->id, $item->revision, $item->status, $accepting, $item->terms->spec, $engine);
    }

    /** Use the last returned item ID as an exclusive cursor. Hidden rows never consume a result slot. */
    public function search(AccessContext $actor, ItemFilter $filter = new ItemFilter(), ?ItemId $after = null, int $limit = 20): array
    {
        $this->requireLimit($limit);
        $candidates = $this->engines->candidates($filter);
        if ($candidates === null) {
            return [];
        }
        $result = [];
        do {
            $items = $this->repository->candidates($candidates, $after, $limit, new RoomAudience($actor, $this->clock->now()));
            $rooms = $this->repository->roomsFor($items);
            $visible = [];
            foreach ($items as $item) {
                $after = $item->id;
                $room = $rooms[$item->roomId->value] ?? throw new DomainException('Unknown room.');
                if ($this->access->visible($room, $actor, $this->clock->now())) {
                    $visible[] = $item;
                }
            }
            $listings = $this->listings($visible);
            foreach ($visible as $item) {
                $engine = $listings[$item->terms->spec->engineId][$item->instanceId->value];
                $view = $this->placement($rooms[$item->roomId->value], $item, $engine);
                if ($filter->accepts($view)) {
                    $result[] = $view;
                    if (count($result) === $limit) {
                        return $result;
                    }
                }
            }
        } while (count($items) === $limit);

        return $result;
    }

    private function listings(array $items): array
    {
        $groups = [];
        foreach ($items as $item) {
            $groups[$item->terms->spec->engineId][] = $item->instanceId;
        }
        $views = [];
        foreach ($groups as $engine => $ids) {
            $provider = $this->engines->provider((string) $engine);
            if ($provider instanceof PublicListings) {
                $views[$engine] = $provider->listings($ids);
                continue;
            }
            foreach ($ids as $id) {
                $views[$engine][$id->value] = $provider->restore($id)->summary(AccessContext::spectator());
            }
        }

        return $views;
    }

    private function requireLimit(int $limit): void
    {
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Catalogue page size must be between 1 and 100.');
        }
    }
}
