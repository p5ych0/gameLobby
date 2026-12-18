<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Storage\Transaction;

interface EngineProvider
{
    public function transaction(): Transaction;

    public function describe(): EngineDescriptor;

    public function validate(ItemSpec $spec, RoomPolicy $room): ValidatedSpec;

    public function create(ValidatedSpec $spec, InstanceId $id): EngineInstance;

    public function restore(InstanceId $id): EngineInstance;
}
