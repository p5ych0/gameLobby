<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Support\ScalarData;
use SensitiveParameter;

/** The host verifies the context and persists idempotency receipts outside this core. */
final readonly class AuthorizedCommand
{
    public array $arguments;

    public function __construct(public string $commandId, public InstanceId $instanceId, public AccessContext $actor,
        public string $action, public int $expectedRevision, #[SensitiveParameter] array $arguments = [], public ?string $sessionId = null)
    {
        $this->arguments = ScalarData::copy($arguments);
    }
}
