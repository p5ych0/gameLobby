<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Policy\Domain;
use P5ych0\GameLobby\Support\ScalarData;

final readonly class ItemView
{
    public array $data;

    public function __construct(public InstanceId $id, public int $revision, public bool $busy, public bool $accepting,
        public ?int $freeSeats = null, public ?Domain $entry = null, array $data = [], public bool $closed = false)
    {
        $this->data = ScalarData::copy($data);
    }

    public function toArray(): array
    {
        return ['id' => $this->id->value, 'revision' => $this->revision, 'busy' => $this->busy, 'accepting' => $this->accepting,
            'freeSeats' => $this->freeSeats, 'entry' => $this->entry?->toArray(), 'data' => $this->data];
    }
}
