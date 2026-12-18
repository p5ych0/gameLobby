<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests\Support;

use DomainException;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Engine\ActionList;
use P5ych0\GameLobby\Engine\ActionPurpose;
use P5ych0\GameLobby\Engine\AuthorizedCommand;
use P5ych0\GameLobby\Engine\CommandResult;
use P5ych0\GameLobby\Engine\EngineAction;
use P5ych0\GameLobby\Engine\ItemView;

final readonly class SlotInstance extends FixtureInstance
{
    public function summary(AccessContext $viewer): ItemView
    {
        $state = $this->store->read($this->id->value);

        return new ItemView($this->id, $state['revision'], $state['busy'], !$state['closed'] && !$state['busy'],
            data: $this->publicData($state, $viewer));
    }

    public function availableActions(AccessContext $actor): ActionList
    {
        $state = $this->store->read($this->id->value);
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
        $this->availableActions($command->actor)->get($command->action);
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
