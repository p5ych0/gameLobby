<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use DomainException;
use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\TableActor;
use P5ych0\CardGames\Table\TableCommand;
use P5ych0\CardGames\Table\TableOperation;
use P5ych0\CardGames\Table\TableStatus;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Engine\ActionList;
use P5ych0\GameLobby\Engine\ActionPurpose;
use P5ych0\GameLobby\Engine\AuthorizedCommand;
use P5ych0\GameLobby\Engine\CloseResult;
use P5ych0\GameLobby\Engine\CommandResult;
use P5ych0\GameLobby\Engine\EngineAction;
use P5ych0\GameLobby\Engine\EngineInstance;
use P5ych0\GameLobby\Engine\ItemView;
use P5ych0\GameLobby\Engine\Participation;
use P5ych0\GameLobby\Engine\SessionAccess;
use P5ych0\GameLobby\Engine\ValidatedSpec;
use P5ych0\GameLobby\Identity\InstanceId;

final readonly class CardInstance implements EngineInstance, SessionAccess
{
    public function __construct(private CardRuntime $runtime, private InstanceId $id)
    {
    }

    public function summary(AccessContext $viewer): ItemView
    {
        $table = $this->runtime->store->find($this->id->value);

        return $this->describe($this->offer($table, $viewer));
    }

    private function describe(CardOffer $offer): ItemView
    {
        $result = $this->runtime->views->from($offer->view, $offer->actions);
        $data = $result->data;
        if ($offer->deficit !== null) {
            $data['funding_requirement'] = $offer->deficit;
        }

        return new ItemView($result->id, $result->revision, $result->busy,
            $result->accepting && $offer->starterAvailable, $result->freeSeats, $result->entry, $data, $result->closed);
    }

    public function participation(AccessContext $actor): ?Participation
    {
        $offer = $this->offer($this->runtime->store->find($this->id->value), $actor);
        if (!$offer->profileActive) {
            return null;
        }
        $view = $this->describe($offer);
        $session = $view->data['session_id'];
        if ($session === null || !in_array($actor->requirePlayer(), array_column($view->data['mapping'], 'player_id'), true)) {
            return null;
        }

        return new Participation($session, $view, 'act', 'ready-next', 'disconnect', 'reconnect', 'leave');
    }

    public function suspend(Room $room, string $playerId): ?string
    {
        $table = $this->runtime->store->find($this->id->value);
        $seat = $table->seat($playerId);
        $match = $table->match();
        if ($seat === null || $match === null || $this->runtime->rosterAccess->visible($room, $seat)) {
            return null;
        }
        if ($seat->disconnectedUntil === null && $table->status() !== TableStatus::Settling) {
            $this->runtime->tables->disconnectParticipant($table->id, $table->revision(), TableActor::system(), $playerId);
        }

        return $match->context->sessionId;
    }

    public function availableActions(AccessContext $actor): ActionList
    {
        $table = $this->runtime->store->find($this->id->value);

        return $this->offer($table, $actor)->actions;
    }

    private function offer(Table $table, AccessContext $actor): CardOffer
    {
        $admission = $this->runtime->rosterAccess->admission;
        [$viewer, $player] = $this->runtime->rosterAccess->viewer($actor);
        $starter = $admission->starterAvailable($table, $viewer);
        $seat = $table->seat($viewer->playerId);
        $otherDevice = $seat !== null && $seat->controllerId !== $viewer->controllerId;
        if (!$viewer->profileActive || $otherDevice) {
            $view = $this->runtime->view($table, TableActor::system(), $viewer, $starter);
            $actions = $viewer->profileActive
                ? new ActionList(new EngineAction('reconnect', 'Take control on this authenticated device', ActionPurpose::Play))
                : new ActionList();

            return new CardOffer($view, $actions, $starter, $viewer->profileActive);
        }

        $view = $this->runtime->view($table, $player, $viewer, $starter);
        $actions = (new CardActions())->from($view, $viewer->playerId);
        $deficit = $admission->deficit($table, $viewer->playerId, $actions);
        if ($deficit !== null) {
            $available = $actions->actions;
            unset($available[$deficit['action']]);
            $actions = new ActionList(...array_values($available));
        }

        return new CardOffer($view, $actions, $starter, $viewer->profileActive, $deficit);
    }

    public function execute(AuthorizedCommand $command): CommandResult
    {
        $this->runtime->unit->requireWrite();
        if ($command->instanceId->value !== $this->id->value) {
            throw new DomainException('A command targets another engine instance.');
        }
        $before = $this->runtime->store->find($this->id->value);
        $this->offer($before, $command->actor)->actions->get($command->action);
        if ($command->sessionId !== null && $command->sessionId !== $before->match()?->context->sessionId) {
            throw new DomainException('The command targets another session.');
        }
        $operation = TableOperation::from($command->action);
        $this->runtime->locks->acquire($before, $command->actor->playerId, $operation);
        if (!$this->runtime->actors->active($command->actor->requirePlayer())) {
            throw new DomainException('Only an active profile may control a table.');
        }
        $arguments = $command->arguments;
        if ($command->action === 'act' || $command->action === 'ready-next') {
            $arguments['session_id'] = $command->sessionId;
        }
        $view = $this->runtime->tables->execute(new TableCommand($this->id->value, $command->expectedRevision,
            $operation, $arguments), $this->runtime->actors->from($command->actor));
        if ($view->status === TableStatus::Settling || ($before->match() === null && $view->matchId !== null)) {
            $this->recordMatch($before);
        }

        return new CommandResult($this->summary($command->actor));
    }

    private function recordMatch(Table $before): void
    {
        $after = $this->runtime->store->find($this->id->value);
        if ($before->match() === null && $after->match() !== null) {
            $this->runtime->history->begin($after);
        }
        $this->runtime->jobs->schedule($after);
    }

    public function configure(ValidatedSpec $spec): void
    {
        $table = $this->runtime->store->find($this->id->value);
        $this->runtime->locks->acquire($table, operation: TableOperation::Close);
        $this->runtime->tables->configure($table->id, $table->revision(), $this->manager($table),
            $this->runtime->configuration->table($spec));
    }

    public function invalidateWaitingConsent(): void
    {
        $table = $this->runtime->store->find($this->id->value);
        $this->runtime->locks->acquire($table, operation: TableOperation::Close);
        $this->runtime->tables->configure($table->id, $table->revision(), $this->manager($table), $table->config());
    }

    public function requestClose(): CloseResult
    {
        $table = $this->runtime->store->find($this->id->value);
        $this->runtime->locks->acquire($table, operation: TableOperation::Close);
        if ($table->status() !== TableStatus::Closed && !$table->draining()) {
            $this->runtime->tables->execute(new TableCommand($table->id, $table->revision(), TableOperation::Close),
                $this->manager($table));
        }

        return new CloseResult($this->runtime->store->find($this->id->value)->status() === TableStatus::Closed);
    }

    private function manager(Table $table): TableActor
    {
        return $this->runtime->actors->owner($table->ownerId, $table->seat($table->ownerId)?->controllerId ?? 'catalogue-system');
    }
}
