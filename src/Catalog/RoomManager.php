<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use Closure;
use DomainException;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Access\RoomAccess;
use P5ych0\GameLobby\Access\RoomInvitation;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\PolicyValidator;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Policy\RuleContext;
use P5ych0\GameLobby\Policy\RuleRegistry;
use P5ych0\GameLobby\Policy\RuleStage;
use P5ych0\GameLobby\Runtime\Clock;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameLobby\Storage\RecordKind;

final readonly class RoomManager
{
    public function __construct(private CatalogRepository $repository, private PolicyValidator $validator,
        private RuleRegistry $rules, private ItemLifecycle $lifecycle, private CatalogViews $views,
        private Clock $clock, private RoomAccess $access = new RoomAccess(), private QuotaGuard $quotas = new QuotaGuard())
    {
    }

    public function createLobby(LobbyId $id, string $name, AccessContext $actor): Lobby
    {
        return $this->repository->store->transaction()->run(function () use ($id, $name, $actor): Lobby {
            if (!$actor->profileActive) {
                throw new DomainException('Only an active profile can own a lobby.');
            }
            $lobby = new Lobby($id, $actor->requirePlayer(), $name);
            $this->repository->store->insert(RecordKind::Lobby, $id->value, $lobby->toArray());

            return $lobby;
        });
    }

    public function create(RoomId $id, LobbyId $lobbyId, string $name, RoomPolicy $policy, AccessContext $actor): RoomView
    {
        $this->validator->validate($policy);

        return $this->repository->store->transaction()->run(function () use ($id, $lobbyId, $name, $policy, $actor): RoomView {
            $this->repository->store->lock(RecordKind::Lobby, $lobbyId->value);
            $lobby = $this->repository->lobby($lobbyId);
            if (!$actor->profileActive || $lobby->ownerId !== $actor->requirePlayer()) {
                throw new DomainException('Only the lobby owner can create a room.');
            }
            $room = new Room($id, $lobbyId, $actor->playerId, $name, $policy);
            $this->repository->store->insert(RecordKind::Room, $id->value, $room->toArray());

            return $this->views->room($id, $actor);
        });
    }

    public function open(RoomId $id, int $revision, AccessContext $actor): RoomView
    {
        return $this->change($id, $revision, $actor, function (Room $room) use ($actor): Room {
            if ($room->status === RoomStatus::Closed) {
                throw new DomainException('A closed room cannot reopen.');
            }
            $this->rules->check($room->policy->required, new RuleContext(RuleStage::Open, $actor));
            $this->checkItems($room, $actor, RuleStage::Open);
            $this->quotas->check($room->policy, $this->repository->items($room->id), true);

            return $room->revise(status: RoomStatus::Open);
        });
    }

    public function pause(RoomId $id, int $revision, AccessContext $actor): RoomView
    {
        return $this->change($id, $revision, $actor, static function (Room $room): Room {
            if ($room->status !== RoomStatus::Open) {
                throw new DomainException('Only an open room can pause.');
            }

            return $room->revise(status: RoomStatus::Paused);
        });
    }

    public function close(RoomId $id, int $revision, AccessContext $actor): RoomView
    {
        return $this->change($id, $revision, $actor, function (Room $room) use ($actor): Room {
            $this->lifecycle->updateRoomItems($room, $actor, true);

            return $room->revise(status: RoomStatus::Closed);
        });
    }

    public function configure(RoomId $id, int $revision, AccessContext $actor, RoomPolicy $policy): RoomView
    {
        $this->validator->validate($policy);

        return $this->change($id, $revision, $actor, function (Room $room) use ($actor, $policy): Room {
            if ($room->status === RoomStatus::Closed) {
                throw new DomainException('A closed room cannot be configured.');
            }
            $this->rules->check($policy->required, new RuleContext(RuleStage::Configure, $actor));
            $updated = $room->revise(policy: $policy);
            $this->quotas->check($policy, $this->repository->items($room->id), false);
            $this->lifecycle->updateRoomItems($updated, $actor, false);
            $this->checkItems($updated, $actor, RuleStage::Configure);
            $this->quotas->check($policy, $this->repository->items($room->id), $room->status === RoomStatus::Open);

            return $updated;
        });
    }

    public function invite(RoomId $id, int $revision, AccessContext $actor, RoomInvitation $invitation): RoomView
    {
        if ($invitation->expiresAt <= $this->clock->now() || $invitation->revoked) {
            throw new DomainException('An invitation must be current.');
        }

        return $this->change($id, $revision, $actor, static function (Room $room) use ($invitation): Room {
            if (isset($room->invitations[$invitation->id])) {
                throw new DomainException('Invitation identifiers are unique.');
            }

            $suspended = $room->suspended;
            unset($suspended[$invitation->recipientId]);

            return $room->revise(invitations: [...array_values($room->invitations), $invitation], suspended: $suspended);
        });
    }

    public function revoke(RoomId $id, int $revision, AccessContext $actor, string $invitationId): RoomView
    {
        return $this->change($id, $revision, $actor, function (Room $room) use ($invitationId): Room {
            $invitation = $room->invitations[$invitationId] ?? throw new DomainException('Unknown invitation.');
            $invitations = $room->invitations;
            $invitations[$invitationId] = new RoomInvitation($invitation->id, $invitation->recipientId, $invitation->expiresAt, true);

            $updated = $room->revise(invitations: $invitations);
            if ($invitation->revoked || $room->policy->visibility === Visibility::Public) {
                return $updated;
            }
            foreach ($updated->invitations as $other) {
                if ($other->recipientId === $invitation->recipientId && !$other->revoked && $other->expiresAt > $this->clock->now()) {
                    return $updated;
                }
            }
            $suspended = $room->suspended;
            $blocked = $this->lifecycle->suspend($updated, $invitation->recipientId);
            if ($blocked !== []) {
                $suspended[$invitation->recipientId] = $blocked;
            }

            return $room->revise(invitations: $invitations, suspended: $suspended);
        });
    }

    private function checkItems(Room $room, AccessContext $actor, RuleStage $stage): void
    {
        foreach ($this->repository->items($room->id) as $item) {
            if ($item->status === ItemStatus::Active) {
                $terms = $item->pending ?? $item->terms;
                $this->rules->check($terms->requirements, new RuleContext($stage, $actor, $terms->spec));
            }
        }
    }

    private function change(RoomId $id, int $revision, AccessContext $actor, Closure $operation): RoomView
    {
        return $this->repository->store->transaction()->run(function () use ($id, $revision, $actor, $operation): RoomView {
            $this->repository->store->lock(RecordKind::Room, $id->value);
            $room = $this->repository->room($id);
            $this->access->requireManager($room, $actor);
            if ($room->revision !== $revision) {
                throw new DomainException('Stale room revision.');
            }
            $after = $operation($room);
            $this->repository->saveRoom($after, $revision);

            return $this->views->room($id, $actor);
        });
    }
}
