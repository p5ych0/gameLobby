<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests\Support;

use DomainException;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Engine\ActionList;
use P5ych0\GameLobby\Engine\ActionPurpose;
use P5ych0\GameLobby\Engine\AuthorizedCommand;
use P5ych0\GameLobby\Engine\CommandResult;
use P5ych0\GameLobby\Engine\EngineAction;
use P5ych0\GameLobby\Engine\ItemView;
use P5ych0\GameLobby\Engine\Participation;
use P5ych0\GameLobby\Engine\SessionAccess;

final readonly class SlotInstance extends FixtureInstance implements SessionAccess
{
    public function summary(AccessContext $viewer): ItemView
    {
        $state = $this->store->read($this->id->value);

        return new ItemView($this->id, $state['revision'], $state['busy'], !$state['closed'] && !$state['busy'],
            data: $this->publicData($state, $viewer));
    }

    public function participation(AccessContext $actor): ?Participation
    {
        $view = $this->summary($actor);

        return $view->data['ownParticipation'] === null ? null : new Participation('round-'.$view->revision, $view, 'collect');
    }

    public function suspend(Room $room, string $playerId): ?string
    {
        $state = $this->store->read($this->id->value);

        return isset($state['members'][$playerId]) ? 'round-'.$state['revision'] : null;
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
