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

final readonly class RouletteInstance extends FixtureInstance
{
    public function summary(AccessContext $viewer): ItemView
    {
        $state = $this->store->read($this->id->value);

        return new ItemView($this->id, $state['revision'], $state['busy'], !$state['closed'] && !$state['busy'],
            data: $this->publicData($state, $viewer) + ['pockets' => $state['spec']['spec']['fields']['pockets']]);
    }

    public function availableActions(AccessContext $actor): ActionList
    {
        $state = $this->store->read($this->id->value);
        if ($state['closed'] || $actor->playerId === null) {
            return new ActionList();
        }
        if (!$state['busy']) {
            return new ActionList(new EngineAction('bet', 'Place bet', ActionPurpose::Enter));
        }

        return isset($state['members'][$actor->playerId])
            ? new ActionList(new EngineAction('resolve', 'Resolve wheel', ActionPurpose::Play)) : new ActionList();
    }

    public function execute(AuthorizedCommand $command): CommandResult
    {
        $state = $this->checked($command);
        $this->availableActions($command->actor)->get($command->action);
        if ($command->action === 'bet') {
            $pocket = $command->arguments['pocket'] ?? null;
            $limits = $state['spec']['spec']['fields']['baseBetChips'];
            $stake = $command->arguments['stake'] ?? null;
            if (!is_int($pocket) || $pocket < 0 || $pocket >= $state['spec']['spec']['fields']['pockets']
                || !is_int($stake) || $stake < $limits['min'] || $stake > $limits['max']) {
                throw new DomainException('Invalid roulette pocket or stake.');
            }
            $state['members'] = [$command->actor->playerId => $command->actor->controllerId];
            $state['busy'] = true;
        } else {
            $state['members'] = [];
            $state['busy'] = false;
            ++$state['rounds'];
        }

        return $this->commit($state, $command->actor);
    }
}
