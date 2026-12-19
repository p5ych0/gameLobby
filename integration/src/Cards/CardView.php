<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\TableConfig;
use P5ych0\CardGames\Table\TableMode;
use P5ych0\CardGames\Table\TableOperation;
use P5ych0\CardGames\Table\TableStatus;
use P5ych0\CardGames\Table\TableView;
use P5ych0\GameLobby\Engine\ItemView;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Policy\Domain;
use P5ych0\GameLobby\Policy\Unit;
use P5ych0\GameLobby\Policy\ValueType;

final readonly class CardView
{
    public function from(TableView $view): ItemView
    {
        $data = $view->toArray();
        // Only quota-checked catalogue removal can close a placed table.
        $data['actions'] = array_values(array_diff($data['actions'], [TableOperation::Close->value]));
        if ($this->busy($view->status)) {
            // An active session receipt must never include unrelated matches.
            $data['history'] = [];
        }

        return $this->build($view->id, $view->revision, $view->config, $view->status, count($view->seats), $view->draining, $data);
    }

    public function listing(Table $table): ItemView
    {
        return $this->build($table->id, $table->revision(), $table->config(), $table->status(), count($table->seats()),
            $table->draining(), ['status' => $table->status()->value, 'occupied' => count($table->seats())]);
    }

    private function busy(TableStatus $status): bool
    {
        return in_array($status, [TableStatus::Running, TableStatus::Paused, TableStatus::Settling], true);
    }

    private function build(string $id, int $revision, TableConfig $config, TableStatus $status, int $occupied, bool $draining, array $data): ItemView
    {
        $entry = $config->funding->mode === TableMode::ScoreOnly ? null :
            new Domain(ValueType::Integer, Unit::WholeChips, $config->funding->buyIn, $config->funding->maximumBuyIn);
        $free = $config->capacity() - $occupied;

        return new ItemView(new InstanceId($id), $revision, $this->busy($status),
            $status === TableStatus::Waiting && !$draining && $free > 0, $free, $entry, $data, $status === TableStatus::Closed);
    }
}
