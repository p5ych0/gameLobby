<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use DomainException;

/** A private view and continuation rights for a single frozen session. */
final readonly class Participation
{
    public array $actions;

    public function __construct(public string $sessionId, public ItemView $view, string ...$actions)
    {
        if ($sessionId === '' || !$view->busy || $view->closed || $view->accepting) {
            throw new DomainException('Expected an active participation.');
        }
        $this->actions = $actions;
    }

    public function requireAction(?string $sessionId, ?string $action): void
    {
        if ($sessionId !== $this->sessionId || !in_array($action, $this->actions, true)) {
            throw new DomainException('Only commands for this current participation are authorized.');
        }
    }
}
