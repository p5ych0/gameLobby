<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Identity\InstanceId;

interface ResponseAuthorizer
{
    public function authorizeResponse(InstanceId $id, AccessContext $actor, ?string $action, bool $replay): void;
}
