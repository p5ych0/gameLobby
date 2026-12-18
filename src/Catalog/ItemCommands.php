<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use DomainException;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Access\RoomAccess;
use P5ych0\GameLobby\Engine\ActionList;
use P5ych0\GameLobby\Engine\AuthorizedCommand;
use P5ych0\GameLobby\Engine\EngineAction;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Policy\PolicyViolation;
use P5ych0\GameLobby\Policy\RuleContext;
use P5ych0\GameLobby\Policy\RuleRegistry;
use P5ych0\GameLobby\Runtime\Clock;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameLobby\Storage\RecordKind;

final readonly class ItemCommands
{
    public function __construct(private CatalogRepository $repository, private EngineAccess $engines, private RuleRegistry $rules,
        private ItemLifecycle $lifecycle, private CatalogViews $views, private Clock $clock, private RoomAccess $access = new RoomAccess())
    {
    }

    public function actions(ItemId $id, AccessContext $actor): ActionList
    {
        $item = $this->repository->item($id);
        $room = $this->repository->room($item->roomId);
        $this->access->requireView($room, $actor, $this->clock->now());
        $actions = [];
        foreach ($this->engines->instance($item)->availableActions($actor)->actions as $action) {
            try {
                $this->requireAction($room, $item, $action, $actor);
                $actions[] = $action;
            } catch (PolicyViolation) {
                continue;
            }
        }

        return new ActionList(...$actions);
    }

    public function execute(ItemId $id, int $itemRevision, AuthorizedCommand $command): PlacementView
    {
        return $this->repository->store->transaction()->run(function () use ($id, $itemRevision, $command): PlacementView {
            $before = $this->repository->item($id);
            $this->repository->store->lock(RecordKind::Room, $before->roomId->value, true);
            $room = $this->repository->room($before->roomId);
            $this->access->requireView($room, $command->actor, $this->clock->now());
            $this->repository->store->lock(RecordKind::Item, $id->value);
            $item = $this->repository->item($id);
            if ($item->revision !== $itemRevision || $item->instanceId->value !== $command->instanceId->value) {
                throw new DomainException('Stale placement or mismatched instance.');
            }
            $instance = $this->engines->instance($item);
            $action = $instance->availableActions($command->actor)->get($command->action);
            $this->requireAction($room, $item, $action, $command->actor);
            $instance->execute($command);
            $after = $this->lifecycle->synchronize($room, $item, $command->actor);
            if ($after === $item) {
                $after = $item->revise($item->status, $item->accepting, pending: $item->pending);
            }
            $this->lifecycle->save($item, $after);

            return $this->views->item($id, $command->actor);
        });
    }

    public function synchronize(ItemId $id, AccessContext $actor): PlacementView
    {
        return $this->repository->store->transaction()->run(function () use ($id, $actor): PlacementView {
            $item = $this->repository->item($id);
            $this->repository->store->lock(RecordKind::Room, $item->roomId->value, true);
            $room = $this->repository->room($item->roomId);
            $this->access->requireView($room, $actor, $this->clock->now());
            $this->repository->store->lock(RecordKind::Item, $id->value);
            $item = $this->repository->item($id);
            $this->lifecycle->save($item, $this->lifecycle->synchronize($room, $item, $actor));

            return $this->views->item($id, $actor);
        });
    }

    private function requireAction(Room $room, RoomItem $item, EngineAction $action, AccessContext $actor): void
    {
        if ($item->status === ItemStatus::Removed || ($action->purpose->admission()
            && ($room->status !== RoomStatus::Open || $item->status !== ItemStatus::Active || !$item->accepting))) {
            throw new PolicyViolation('admission_closed', 'action');
        }
        $this->rules->check($item->terms->requirements, new RuleContext($action->purpose->stage(), $actor, $item->terms->spec));
    }
}
