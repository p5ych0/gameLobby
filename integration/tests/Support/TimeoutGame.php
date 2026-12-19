<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use P5ych0\CardGames\Game\Game;
use P5ych0\CardGames\Game\GameCommand;
use P5ych0\CardGames\Game\GameSettlement;
use P5ych0\CardGames\Game\GameView;
use P5ych0\CardGames\Game\HandlesTimeout;
use P5ych0\CardGames\Game\HandlesCancellation;
use P5ych0\CardGames\Game\ProvidesSettlement;
use P5ych0\CardGames\Game\RefundableBeforePlay;
use P5ych0\CardGames\Game\Viewer;
use P5ych0\CardGames\Games\Holdem\HoldemGame;

/** Host-supplied variant: fold the disconnected actor when the response deadline expires. */
final readonly class TimeoutGame implements Game, HandlesTimeout, HandlesCancellation, ProvidesSettlement, RefundableBeforePlay
{
    public function __construct(private HoldemGame $game)
    {
    }

    public function view(Viewer $viewer): GameView
    {
        return $this->game->view($viewer);
    }

    public function act(GameCommand $command): void
    {
        $this->game->act($command);
    }

    public function timeout(string $playerId, int $deadline): void
    {
        $this->game->act(new GameCommand($playerId, 'fold', 0));
    }

    public function cancel(): void
    {
        $this->game->act(new GameCommand($this->game->state['actor'], 'fold', 0));
    }

    public function canRefundOriginalContributions(): bool
    {
        return $this->game->canRefundOriginalContributions();
    }

    public function snapshot(): array
    {
        return $this->game->snapshot();
    }

    public function settlement(): GameSettlement
    {
        return $this->game->settlement();
    }
}
