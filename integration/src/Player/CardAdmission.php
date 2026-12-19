<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Player;

use P5ych0\CardGames\Table\FundingAmount;
use P5ych0\CardGames\Table\StartPolicy;
use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\TableMode;
use P5ych0\CardGames\Table\TableStatus;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Engine\ActionList;
use P5ych0\GamePlayer\Funds\Accounts;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;

/** Host policies evaluated freshly for each personal read and command. */
final readonly class CardAdmission
{
    public function __construct(private PgPlayerStore $players)
    {
    }

    public function starterAvailable(Table $table, ?AccessContext $current = null): bool
    {
        if ($table->status() !== TableStatus::Waiting || $table->config()->startPolicy !== StartPolicy::Owner) {
            return true;
        }
        if ($current?->playerId === $table->ownerId) {
            return $current->profileActive;
        }

        return ($this->players->read(RecordKind::Profile, $table->ownerId)['status'] ?? null) === ProfileStatus::Active->value;
    }

    public function deficit(Table $table, ?string $player, ActionList $actions): ?array
    {
        if ($player === null || $table->status() !== TableStatus::Waiting
            || $table->config()->funding->mode !== TableMode::ProfileReserved) {
            return null;
        }
        $seat = $table->seat($player);
        $action = $seat === null ? 'join' : 'ready';
        if (!isset($actions->actions[$action])) {
            return null;
        }
        // An invalid retained amount requires leaving and joining again, not funding ready.
        if ($seat !== null && ($seat->reservation !== null || !$table->config()->funding->accepts($seat->buyIn))) {
            return null;
        }
        $chips = $seat?->buyIn ?? $table->config()->funding->buyIn;
        $required = FundingAmount::wholeChips($chips);
        $available = (new Accounts($this->players))->balance(new PlayerId($player), new AssetId($required->asset))->available->units;
        if ($available >= $required->units) {
            return null;
        }

        return ['reason' => 'insufficient_funds', 'action' => $action,
            'asset' => $required->asset, 'unit' => 'accounting_units', 'units_per_chip' => 2,
            'required' => $required->units, 'available' => $available, 'deficit' => $required->units - $available];
    }
}
