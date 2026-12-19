<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use DomainException;
use P5ych0\GameIntegration\Player\CardAdmission;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\TableActor;
use P5ych0\CardGames\Table\TableCommand;
use P5ych0\CardGames\Table\TableOperation;
use P5ych0\CardGames\Table\TableStatus;
use P5ych0\CardGames\Table\TableView;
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
        $view = $this->view($table, $viewer);

        $deficit = $this->deficit($table, $viewer);
        $result = $this->runtime->views->from($view, $this->actions($table, $viewer, $deficit, $view));
        $admission = new CardAdmission(new PgPlayerStore($this->runtime->unit));
        $data = $result->data;
        if ($deficit !== null) {
            $data['funding_requirement'] = $deficit;
        }

        return new ItemView($result->id, $result->revision, $result->busy,
            $result->accepting && $admission->starterAvailable($table), $result->freeSeats, $result->entry, $data, $result->closed);
    }

    private function view(Table $table, AccessContext $actor): TableView
    {
        $seat = $table->seat($actor->playerId);
        if (!$actor->profileActive || ($seat !== null && $seat->controllerId !== $actor->controllerId)) {
            return $this->runtime->view($table, TableActor::system());
        }

        return $this->runtime->view($table, $this->runtime->actors->from($actor));
    }

    public function participation(AccessContext $actor): ?Participation
    {
        $view = $this->summary($actor);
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

        return $this->actions($table, $actor, $this->deficit($table, $actor));
    }

    private function deficit(Table $table, AccessContext $actor): ?array
    {
        return $actor->profileActive
            ? (new CardAdmission(new PgPlayerStore($this->runtime->unit)))->deficit($table, $actor->playerId) : null;
    }

    private function actions(Table $table, AccessContext $actor, ?array $deficit, ?TableView $view = null): ActionList
    {
        if (!$actor->profileActive) {
            return new ActionList();
        }
        $seat = $table->seat($actor->playerId);
        if ($seat !== null && $seat->controllerId !== $actor->controllerId) {
            return new ActionList(new EngineAction('reconnect', 'Take control on this authenticated device', ActionPurpose::Play));
        }
        $view ??= $this->view($table, $actor);

        $actions = (new CardActions())->from($view, $actor->playerId)->actions;
        if ($deficit !== null) {
            unset($actions[$deficit['action']]);
        }

        return new ActionList(...array_values($actions));
    }

    public function execute(AuthorizedCommand $command): CommandResult
    {
        $this->runtime->unit->requireWrite();
        if ($command->instanceId->value !== $this->id->value) {
            throw new DomainException('A command targets another engine instance.');
        }
        $before = $this->runtime->store->find($this->id->value);
        $this->actions($before, $command->actor, $this->deficit($before, $command->actor))->get($command->action);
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
