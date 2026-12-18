<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Policy\PolicyViolation;

final readonly class ActionList
{
    public array $actions;

    public function __construct(EngineAction ...$actions)
    {
        $indexed = [];
        foreach ($actions as $action) {
            if (isset($indexed[$action->id]) || $action->id === '') {
                throw new PolicyViolation('invalid_action', $action->id);
            }
            $indexed[$action->id] = $action;
        }
        $this->actions = $indexed;
    }

    public function get(string $id): EngineAction
    {
        return $this->actions[$id] ?? throw new PolicyViolation('action_unavailable', 'action');
    }
}
