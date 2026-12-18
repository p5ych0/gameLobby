<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Identity\InstanceId;

interface StartAuthorizer
{
    public function authorizeStart(InstanceId $id, Room $room): void;
}
