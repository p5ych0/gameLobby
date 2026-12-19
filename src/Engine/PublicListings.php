<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Identity\InstanceId;

interface PublicListings
{
    /** @param list<InstanceId> $ids @return array<string, ItemView> Public metadata only, keyed by instance ID. */
    public function listings(array $ids): array;
}
