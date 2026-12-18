<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use P5ych0\CardGames\Table\TableMode;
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
        $entry = $view->config->funding->mode === TableMode::ScoreOnly ? null :
            new Domain(ValueType::Integer, Unit::WholeChips, $view->config->funding->buyIn, $view->config->funding->maximumBuyIn);
        $busy = in_array($view->status, [TableStatus::Running, TableStatus::Paused, TableStatus::Settling], true);
        $free = $view->config->capacity() - count($view->seats);

        return new ItemView(new InstanceId($view->id), $view->revision, $busy,
            $view->status === TableStatus::Waiting && !$view->draining && $free > 0, $free, $entry, $view->toArray());
    }
}
