<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use DomainException;
use P5ych0\GameLobby\Access\RoomInvitation;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Support\ScalarData;

final readonly class Room
{
    public array $invitations;
    /** Explicitly suspended sessions indexed by participant and item. */
    public array $suspended;

    public function __construct(public RoomId $id, public LobbyId $lobbyId, public string $ownerId, public string $name,
        public RoomPolicy $policy, public RoomStatus $status = RoomStatus::Draft, public int $revision = 0, array $invitations = [], array $suspended = [])
    {
        $copy = [];
        foreach ($invitations as $invitation) {
            if (!$invitation instanceof RoomInvitation || isset($copy[$invitation->id])) {
                throw new DomainException('Invalid room invitations.');
            }
            $copy[$invitation->id] = $invitation;
        }
        $this->invitations = $copy;
        $this->suspended = $policy->visibility === Visibility::Public ? [] : ScalarData::copy($suspended);
    }

    public function revise(?RoomPolicy $policy = null, ?RoomStatus $status = null, ?array $invitations = null, ?array $suspended = null): self
    {
        return new self($this->id, $this->lobbyId, $this->ownerId, $this->name, $policy ?? $this->policy,
            $status ?? $this->status, $this->revision + 1, $invitations ?? $this->invitations, $suspended ?? $this->suspended);
    }

    public function toArray(): array
    {
        return ['id' => $this->id->value, 'lobby' => $this->lobbyId->value, 'owner' => $this->ownerId, 'name' => $this->name,
            'policy' => $this->policy->toArray(), 'status' => $this->status->value, 'revision' => $this->revision,
            'suspended' => $this->suspended,
            'invitations' => array_values(array_map(static fn (RoomInvitation $invitation): array => $invitation->toArray(), $this->invitations))];
    }

    public static function fromArray(array $data): self
    {
        return new self(new RoomId($data['id']), new LobbyId($data['lobby']), $data['owner'], $data['name'],
            RoomPolicy::fromArray($data['policy']), RoomStatus::from($data['status']), $data['revision'],
            array_map(static fn (array $invitation): RoomInvitation => RoomInvitation::fromArray($invitation), $data['invitations']), $data['suspended']);
    }
}
