<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests\Support;

use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Engine\ActionList;
use P5ych0\GameLobby\Engine\ActionPurpose;
use P5ych0\GameLobby\Engine\AuthorizedCommand;
use P5ych0\GameLobby\Engine\CommandResult;
use P5ych0\GameLobby\Engine\EngineAction;
use P5ych0\GameLobby\Engine\ItemView;
use P5ych0\GameLobby\Policy\Domain;
use P5ych0\GameLobby\Policy\Unit;
use P5ych0\GameLobby\Policy\ValueType;

final readonly class CardInstance extends FixtureInstance
{
    public function summary(AccessContext $viewer): ItemView
    {
        $state = $this->store->read($this->id->value);
        $fields = $state['spec']['spec']['fields'];
        $entry = isset($fields['buyInChips']) ? new Domain(ValueType::Integer, Unit::WholeChips, values: [$fields['buyInChips']]) : null;

        return new ItemView($this->id, $state['revision'], $state['busy'], !$state['closed'] && !$state['busy'],
            max($fields['players']) - count($state['members']), $entry, $this->publicData($state, $viewer));
    }

    public function availableActions(AccessContext $actor): ActionList
    {
        $state = $this->store->read($this->id->value);
        if ($state['closed'] || $actor->playerId === null) {
            return new ActionList();
        }
        $member = isset($state['members'][$actor->playerId]);
        if ($state['busy']) {
            return $member ? new ActionList(new EngineAction('finish', 'Finish fixture', ActionPurpose::Play)) : new ActionList();
        }
        $actions = [];
        $allowed = $state['spec']['spec']['fields']['players'];
        if (!$member && count($state['members']) < max($allowed)) {
            $actions[] = new EngineAction('join', 'Join', ActionPurpose::Enter);
        }
        if ($member) {
            $actions[] = new EngineAction('leave', 'Leave', ActionPurpose::Exit);
            if (in_array(count($state['members']), $allowed, true)) {
                $actions[] = new EngineAction('start', 'Start fixture', ActionPurpose::Start);
            }
        }

        return new ActionList(...$actions);
    }

    public function execute(AuthorizedCommand $command): CommandResult
    {
        $state = $this->checked($command);
        $this->availableActions($command->actor)->get($command->action);
        switch ($command->action) {
            case 'join':
                $state['members'][$command->actor->playerId] = $command->actor->controllerId;
                break;
            case 'leave':
                unset($state['members'][$command->actor->playerId]);
                break;
            case 'start':
                $state['busy'] = true;
                break;
            case 'finish':
                $state['busy'] = false;
                $state['members'] = [];
                ++$state['rounds'];
                break;
        }

        return $this->commit($state, $command->actor);
    }
}
