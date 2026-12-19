<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use DomainException;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Engine\SessionAccess;
use P5ych0\GameLobby\Engine\ValidatedSpec;
use P5ych0\GameLobby\Policy\PolicyViolation;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameLobby\Storage\RecordKind;

final readonly class ItemLifecycle
{
    public function __construct(private CatalogRepository $repository, private EngineAccess $engines)
    {
    }

    public function configure(Room $room, RoomItem $item, ItemSpec $spec, AccessContext $actor): RoomItem
    {
        if ($item->status === ItemStatus::Removed || $item->status === ItemStatus::Draining
            || $spec->engineId !== $item->terms->spec->engineId || $spec->profileId !== $item->terms->spec->profileId) {
            throw new DomainException('An existing placement cannot change engine, profile or closing state.');
        }
        $terms = $this->engines->validate($spec, $room->policy, $room->ownerId);

        return $this->apply($item, $terms, $actor);
    }

    public function revalidate(Room $room, RoomItem $item, AccessContext $actor): RoomItem
    {
        if (in_array($item->status, [ItemStatus::Removed, ItemStatus::Draining], true)) {
            return $item;
        }
        try {
            $terms = $this->engines->validate(($item->pending ?? $item->terms)->spec, $room->policy, $room->ownerId);
        } catch (PolicyViolation) {
            $instance = $this->engines->instance($item);
            $busy = $instance->summary($actor)->busy;
            if (!$busy) {
                $instance->invalidateWaitingConsent();
            }

            return $item->revise($busy ? ItemStatus::Active : ItemStatus::Suspended, false);
        }

        return $this->apply($item, $terms, $actor);
    }

    private function apply(RoomItem $item, ValidatedSpec $terms, AccessContext $actor): RoomItem
    {
        $instance = $this->engines->instance($item);
        if ($instance->summary($actor)->busy) {
            return $item->revise(ItemStatus::Active, false, pending: $terms);
        }
        if ($terms->toArray() !== $item->terms->toArray() || !$item->accepting) {
            $instance->configure($terms);
        }

        return $item->revise(ItemStatus::Active, true, $terms);
    }

    public function remove(RoomItem $item): RoomItem
    {
        if ($item->status === ItemStatus::Removed) {
            return $item;
        }
        $result = $this->engines->instance($item)->requestClose();

        return $item->revise($result->closed ? ItemStatus::Removed : ItemStatus::Draining, false);
    }

    public function synchronize(Room $room, RoomItem $item, AccessContext $actor): RoomItem
    {
        if ($item->status === ItemStatus::Removed) {
            return $item;
        }
        $summary = $this->engines->instance($item)->summary($actor);
        if ($summary->closed) {
            return $item->revise(ItemStatus::Removed, false);
        }
        if ($summary->busy) {
            return $item;
        }
        if ($item->status === ItemStatus::Draining || $room->status === RoomStatus::Closed) {
            return $this->remove($item);
        }
        if (!$item->accepting || $item->pending !== null) {
            return $this->revalidate($room, $item, $actor);
        }

        return $item;
    }

    public function save(RoomItem $before, RoomItem $after): void
    {
        if ($before !== $after) {
            $this->repository->saveItem($after, $before->revision);
        }
    }

    /** The caller owns the exclusive room lock. Acquire item locks before engine locks. */
    private function lockedItems(Room $room): array
    {
        $items = $this->repository->items($room->id);
        usort($items, static fn (RoomItem $left, RoomItem $right): int => strcmp($left->id->value, $right->id->value));
        foreach ($items as $item) {
            $this->repository->store->lock(RecordKind::Item, $item->id->value);
        }

        return $items;
    }

    public function suspend(Room $room, string $playerId): array
    {
        $blocked = [];
        foreach ($this->lockedItems($room) as $item) {
            if (!in_array($item->status, [ItemStatus::Active, ItemStatus::Draining], true)) {
                continue;
            }
            $instance = $this->engines->instance($item);
            if ($instance instanceof SessionAccess) {
                $session = $instance->suspend($room, $playerId);
                if ($session !== null) {
                    $blocked[$item->id->value] = $session;
                    $this->save($item, $item->revise($item->status, $item->accepting, pending: $item->pending));
                }
            }
        }

        return $blocked;
    }

    public function updateRoomItems(Room $room, AccessContext $actor, bool $closing): void
    {
        foreach ($this->lockedItems($room) as $current) {
            $after = $closing ? $this->remove($current) : $this->revalidate($room, $current, $actor);
            $this->save($current, $after);
        }
    }
}
