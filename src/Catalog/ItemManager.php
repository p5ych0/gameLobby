<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use Closure;
use DomainException;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Access\RoomAccess;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RuleContext;
use P5ych0\GameLobby\Policy\RuleRegistry;
use P5ych0\GameLobby\Policy\RuleStage;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameLobby\Storage\RecordKind;

final readonly class ItemManager
{
    public function __construct(private CatalogRepository $repository, private EngineAccess $engines, private RuleRegistry $rules,
        private ItemLifecycle $lifecycle, private CatalogViews $views, private RoomAccess $access = new RoomAccess(),
        private QuotaGuard $quotas = new QuotaGuard())
    {
    }

    public function add(RoomId $roomId, int $roomRevision, ItemId $id, InstanceId $instanceId, ItemSpec $spec, AccessContext $actor): PlacementView
    {
        return $this->repository->store->transaction()->run(function () use ($roomId, $roomRevision, $id, $instanceId, $spec, $actor): PlacementView {
            $room = $this->lockRoom($roomId, $roomRevision, $actor);
            $terms = $this->engines->validate($spec, $room->policy, $room->ownerId);
            $this->rules->check($terms->requirements, new RuleContext(RuleStage::Add, $actor, $terms->spec));
            $item = new RoomItem($id, $roomId, $instanceId, $terms, ItemStatus::Reserved, false);
            $this->quotas->check($room->policy, [...$this->repository->items($roomId), $item], false);
            $this->repository->store->insert(RecordKind::Item, $id->value, $item->toArray());
            $placement = hash('sha256', json_encode([$spec->engineId, $instanceId->value], JSON_THROW_ON_ERROR));
            $this->repository->store->insert(RecordKind::Placement, $placement, ['item' => $id->value]);
            $this->engines->provider($spec->engineId)->create($terms, $instanceId);
            $this->repository->saveItem($item->revise(ItemStatus::Active, true), 0);
            $this->quotas->check($room->policy, $this->repository->items($roomId), $room->status === RoomStatus::Open);
            $this->repository->saveRoom($room->revise(), $roomRevision);

            return $this->views->item($id, $actor);
        });
    }

    public function configure(ItemId $id, int $roomRevision, int $itemRevision, ItemSpec $spec, AccessContext $actor): PlacementView
    {
        return $this->change($id, $roomRevision, $itemRevision, $actor, function (Room $room, RoomItem $item) use ($spec, $actor): RoomItem {
            $terms = $this->engines->validate($spec, $room->policy, $room->ownerId);
            $this->rules->check($terms->requirements, new RuleContext(RuleStage::Configure, $actor, $terms->spec));

            return $this->lifecycle->configure($room, $item, $spec, $actor);
        });
    }

    public function remove(ItemId $id, int $roomRevision, int $itemRevision, AccessContext $actor): PlacementView
    {
        return $this->change($id, $roomRevision, $itemRevision, $actor,
            fn (Room $room, RoomItem $item): RoomItem => $this->lifecycle->remove($item));
    }

    private function change(ItemId $id, int $roomRevision, int $itemRevision, AccessContext $actor, Closure $operation): PlacementView
    {
        return $this->repository->store->transaction()->run(function () use ($id, $roomRevision, $itemRevision, $actor, $operation): PlacementView {
            $placement = $this->repository->item($id);
            $room = $this->lockRoom($placement->roomId, $roomRevision, $actor);
            $this->repository->store->lock(RecordKind::Item, $id->value);
            $item = $this->repository->item($id);
            if ($item->revision !== $itemRevision) {
                throw new DomainException('Stale item revision.');
            }
            $after = $operation($room, $item);
            $this->lifecycle->save($item, $after);
            $this->quotas->check($room->policy, $this->repository->items($room->id), $room->status === RoomStatus::Open);
            $this->repository->saveRoom($room->revise(), $roomRevision);

            return $this->views->item($id, $actor);
        });
    }

    private function lockRoom(RoomId $id, int $revision, AccessContext $actor): Room
    {
        $this->repository->store->lock(RecordKind::Room, $id->value);
        $room = $this->repository->room($id);
        $this->access->requireManager($room, $actor);
        if ($room->revision !== $revision || $room->status === RoomStatus::Closed) {
            throw new DomainException('The room is closed or its revision changed.');
        }

        return $room;
    }
}
