<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Engines;

use DomainException;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Engine\AuthorizedCommand;
use P5ych0\GameLobby\Engine\CloseResult;
use P5ych0\GameLobby\Engine\CommandResult;
use P5ych0\GameLobby\Engine\EngineInstance;
use P5ych0\GameLobby\Engine\Participation;
use P5ych0\GameLobby\Engine\SessionAccess;
use P5ych0\GameLobby\Engine\ValidatedSpec;
use P5ych0\GameLobby\Identity\InstanceId;

abstract readonly class DemoInstance implements EngineInstance, SessionAccess
{
    public function __construct(protected DemoEngineStore $store, protected InstanceId $id)
    {
        $store->read($id->value);
    }

    public function participation(AccessContext $actor): ?Participation
    {
        $view = $this->summary($actor);
        if ($view->data['session_id'] === null) {
            return null;
        }

        return new Participation($view->data['session_id'], $view, ...array_keys($this->availableActions($actor)->actions));
    }

    public function suspend(Room $room, string $playerId): ?string
    {
        $state = $this->store->read($this->id->value);

        return isset($state['members'][$playerId]) && $playerId !== $room->ownerId ? 'round-'.$state['rounds'] : null;
    }

    protected function checked(AuthorizedCommand $command): array
    {
        $state = $this->store->read($this->id->value);
        if ($command->instanceId->value !== $this->id->value || $command->expectedRevision !== $state['revision'] || $state['closed']) {
            throw new DomainException('Stale engine revision, wrong instance or closed engine.');
        }
        if ($command->sessionId !== null && (!$state['busy'] || $command->sessionId !== 'round-'.$state['rounds'])) {
            throw new DomainException('The command targets another round.');
        }
        $actor = $command->actor->requirePlayer();
        if (isset($state['members'][$actor]) && $state['members'][$actor] !== $command->actor->controllerId) {
            throw new DomainException('Another controller owns this participation.');
        }

        return $state;
    }

    protected function commit(array $state, AccessContext $actor): CommandResult
    {
        ++$state['revision'];
        $this->store->save($this->id->value, $state);

        return new CommandResult($this->summary($actor));
    }

    protected function publicData(array $state, AccessContext $viewer): array
    {
        $own = $viewer->playerId !== null && isset($state['members'][$viewer->playerId]);
        if ($own && $state['members'][$viewer->playerId] !== $viewer->controllerId) {
            throw new DomainException('A replaced controller cannot read private participation.');
        }

        return ['rounds' => $state['rounds'], 'participants' => count($state['members']),
            'session_id' => $own ? 'round-'.$state['rounds'] : null,
            'ownParticipation' => $own ? $viewer->playerId : null, 'consentInvalidations' => $state['consentInvalidations']];
    }

    public function configure(ValidatedSpec $spec): void
    {
        $state = $this->store->read($this->id->value);
        if ($state['busy']) {
            throw new DomainException('An active match keeps its original terms.');
        }
        $state['spec'] = $spec->toArray();
        $this->store->save($this->id->value, $state);
        $this->invalidateWaitingConsent();
    }

    public function invalidateWaitingConsent(): void
    {
        $state = $this->store->read($this->id->value);
        if ($state['busy']) {
            throw new DomainException('Active consent cannot be revoked.');
        }
        ++$state['consentInvalidations'];
        ++$state['revision'];
        $state['members'] = [];
        $this->store->save($this->id->value, $state);
    }

    public function requestClose(): CloseResult
    {
        $state = $this->store->read($this->id->value);
        if (!$state['busy']) {
            $state['closed'] = true;
            $state['members'] = [];
        }
        ++$state['revision'];
        $this->store->save($this->id->value, $state);

        return new CloseResult($state['closed']);
    }
}
