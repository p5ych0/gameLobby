<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Access\AccessContext;

interface EngineInstance
{
    public function summary(AccessContext $viewer): ItemView;

    public function availableActions(AccessContext $actor): ActionList;

    public function execute(AuthorizedCommand $command): CommandResult;

    public function configure(ValidatedSpec $spec): void;

    public function invalidateWaitingConsent(): void;

    public function requestClose(): CloseResult;
}
