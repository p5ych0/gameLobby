<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Engines;

use DomainException;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Engine\ActionList;
use P5ych0\GameLobby\Engine\ActionPurpose;
use P5ych0\GameLobby\Engine\AuthorizedCommand;
use P5ych0\GameLobby\Engine\CommandResult;
use P5ych0\GameLobby\Engine\EngineAction;

final readonly class SlotInstance extends DemoInstance
{
    public const string ENGINE = 'slot';

    protected function actions(array $state, AccessContext $actor): ActionList
    {
        if ($state['closed'] || $actor->playerId === null) {
            return new ActionList();
        }
        if (!$state['busy']) {
            return new ActionList(new EngineAction('spin', 'Spin', ActionPurpose::Enter));
        }

        return isset($state['members'][$actor->playerId])
            ? new ActionList(new EngineAction('collect', 'Collect', ActionPurpose::Exit)) : new ActionList();
    }

    public function execute(AuthorizedCommand $command): CommandResult
    {
        $state = $this->checked($command);
        $this->actions($state, $command->actor)->get($command->action);
        if ($command->action === 'spin') {
            $limits = $state['spec']['spec']['fields']['baseBetChips'];
            $stake = $command->arguments['stake'] ?? null;
            if (!is_int($stake) || $stake < $limits['min'] || $stake > $limits['max']) {
                throw new DomainException('Stake outside slot limits.');
            }
            $state['members'] = [$command->actor->playerId => $command->actor->controllerId];
            $state['busy'] = true;
        } else {
            $state['busy'] = false;
            $state['members'] = [];
            ++$state['rounds'];
        }

        return $this->commit($state, $command->actor);
    }
}
