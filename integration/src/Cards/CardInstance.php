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
use P5ych0\GameLobby\Engine\ActionList;
use P5ych0\GameLobby\Engine\ActionPurpose;
use P5ych0\GameLobby\Engine\AuthorizedCommand;
use P5ych0\GameLobby\Engine\CloseResult;
use P5ych0\GameLobby\Engine\CommandResult;
use P5ych0\GameLobby\Engine\EngineAction;
use P5ych0\GameLobby\Engine\EngineInstance;
use P5ych0\GameLobby\Engine\ItemView;
use P5ych0\GameLobby\Engine\ValidatedSpec;
use P5ych0\GameLobby\Identity\InstanceId;

final readonly class CardInstance implements EngineInstance
{
    public function __construct(private CardRuntime $runtime, private InstanceId $id)
    {
    }

    public function summary(AccessContext $viewer): ItemView
    {
        $table = $this->runtime->store->find($this->id->value);
        $seat = $table->seat($viewer->playerId);
        if ($seat !== null && $seat->controllerId !== $viewer->controllerId) {
            return $this->runtime->views->from($this->runtime->tables->view($this->id->value, TableActor::system()));
        }

        return $this->runtime->views->from($this->runtime->tables->view($this->id->value, $this->runtime->actors->from($viewer)));
    }

    public function availableActions(AccessContext $actor): ActionList
    {
        $table = $this->runtime->store->find($this->id->value);
        $seat = $table->seat($actor->playerId);
        if ($seat !== null && $seat->controllerId !== $actor->controllerId) {
            return new ActionList(new EngineAction('reconnect', 'Take control on this authenticated device', ActionPurpose::Play));
        }
        $view = $this->runtime->tables->view($this->id->value, $this->runtime->actors->from($actor));

        return (new CardActions())->from($view, $actor->playerId);
    }

    public function execute(AuthorizedCommand $command): CommandResult
    {
        $this->runtime->unit->requireWrite();
        if ($command->instanceId->value !== $this->id->value) {
            throw new DomainException('A command targets another engine instance.');
        }
        $this->availableActions($command->actor)->get($command->action);
        $before = $this->runtime->store->find($this->id->value);
        $operation = TableOperation::from($command->action);
        $this->runtime->locks->acquire($before, $command->actor->playerId, $operation);
        $arguments = $command->arguments;
        if ($command->action === 'act' || $command->action === 'ready-next') {
            $arguments['session_id'] = $command->sessionId;
        }
        $view = $this->runtime->tables->execute(new TableCommand($this->id->value, $command->expectedRevision,
            $operation, $arguments), $this->runtime->actors->from($command->actor));
        $after = $this->runtime->store->find($this->id->value);
        if ($before->match() === null && $after->match() !== null) {
            $this->runtime->history->begin($after);
        }
        $this->runtime->jobs->schedule($after);

        return new CommandResult($this->runtime->views->from($view));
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
