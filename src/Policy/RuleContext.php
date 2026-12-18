<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Engine\ItemSpec;

final readonly class RuleContext
{
    public function __construct(public RuleStage $stage, public AccessContext $actor, public ?ItemSpec $spec = null)
    {
    }
}
