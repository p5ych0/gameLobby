<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use P5ych0\GameLobby\Engine\ValidatedSpec;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;

/** Current terms remain frozen while an engine is busy; pending terms govern its next match. */
final readonly class RoomItem
{
    public function __construct(public ItemId $id, public RoomId $roomId, public InstanceId $instanceId,
        public ValidatedSpec $terms, public ItemStatus $status = ItemStatus::Active, public bool $accepting = true,
        public ?ValidatedSpec $pending = null, public int $revision = 0)
    {
    }

    public function revise(ItemStatus $status, bool $accepting, ?ValidatedSpec $terms = null, ?ValidatedSpec $pending = null): self
    {
        return new self($this->id, $this->roomId, $this->instanceId, $terms ?? $this->terms,
            $status, $accepting, $pending, $this->revision + 1);
    }

    public static function placementKey(string $engine, string $instance): string
    {
        return hash('sha256', json_encode([$engine, $instance], JSON_THROW_ON_ERROR));
    }

    public function toArray(): array
    {
        return ['id' => $this->id->value, 'room' => $this->roomId->value, 'instance' => $this->instanceId->value,
            'engine' => $this->terms->spec->engineId, 'terms' => $this->terms->toArray(), 'status' => $this->status->value,
            'accepting' => $this->accepting, 'pending' => $this->pending?->toArray(), 'revision' => $this->revision];
    }

    public static function fromArray(array $data): self
    {
        return new self(new ItemId($data['id']), new RoomId($data['room']), new InstanceId($data['instance']),
            ValidatedSpec::fromArray($data['terms']), ItemStatus::from($data['status']), $data['accepting'],
            $data['pending'] === null ? null : ValidatedSpec::fromArray($data['pending']), $data['revision']);
    }
}
