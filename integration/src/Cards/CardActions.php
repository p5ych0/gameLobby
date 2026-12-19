<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use P5ych0\CardGames\Table\TableOperation;
use P5ych0\CardGames\Table\TableView;
use P5ych0\GameLobby\Engine\ActionList;
use P5ych0\GameLobby\Engine\ActionPurpose;
use P5ych0\GameLobby\Engine\EngineAction;

final readonly class CardActions
{
    public function from(TableView $view, ?string $actor): ActionList
    {
        $actions = [];
        foreach ($view->actions as $name) {
            if ($name === TableOperation::Close->value) {
                continue;
            }
            $actions[] = new EngineAction($name, $name, $this->purpose(TableOperation::from($name)));
        }
        if ($view->game !== null && $view->game->actions !== []) {
            $actions[] = new EngineAction('act', 'Play a legal game action', ActionPurpose::Play);
        }
        foreach ($view->seats as $seat) {
            if ($seat['player_id'] === $actor) {
                $actions[] = new EngineAction($seat['connected'] ? 'disconnect' : 'reconnect', 'Connection', ActionPurpose::Play);
            }
        }

        return new ActionList(...$actions);
    }

    private function purpose(TableOperation $operation): ActionPurpose
    {
        return match ($operation) {
            TableOperation::Join => ActionPurpose::Enter,
            TableOperation::Ready, TableOperation::Unready => ActionPurpose::Prepare,
            TableOperation::Start => ActionPurpose::Start,
            TableOperation::Leave => ActionPurpose::Exit,
            TableOperation::Close, TableOperation::Cancel, TableOperation::Revoke => ActionPurpose::Manage,
            default => ActionPurpose::Play,
        };
    }
}
