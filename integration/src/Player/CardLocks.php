<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Player;

use P5ych0\CardGames\Table\HouseAccount;
use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\StartPolicy;
use P5ych0\CardGames\Table\TableStatus;
use P5ych0\CardGames\Table\TableMode;
use P5ych0\CardGames\Table\TableOperation;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\GamePlayer\Funds\AccountKey;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Storage\RecordKind;

final readonly class CardLocks
{
    public function __construct(private PgPlayerStore $players)
    {
    }

    /** Call after room/item/table/session locks, before any account or reservation write. */
    public function acquire(Table $table, ?string $actorId = null, TableOperation $operation = TableOperation::Settle): void
    {
        $ids = $this->participants($table, $operation);
        if ($actorId !== null) {
            $ids[] = $actorId;
        }
        $keys = [];
        if ($this->movesFunds($table, $operation)) {
            foreach (array_unique($ids) as $id) {
                $keys[] = (new AccountKey(new PlayerId($id), new AssetId('CHIP')))->value;
            }
        }
        sort($keys, SORT_STRING);
        $this->players->lock(RecordKind::Account, $keys);
        if ($actorId !== null || $operation === TableOperation::Expire
            || ($operation === TableOperation::Close && $table->match() === null)) {
            $this->players->lock(RecordKind::Profile, array_values(array_unique($ids)));
        }
    }

    private function participants(Table $table, TableOperation $operation): array
    {
        $ids = [];
        if ($table->status() === TableStatus::Waiting && $table->config()->startPolicy === StartPolicy::Owner
            && in_array($operation, [TableOperation::Join, TableOperation::Ready, TableOperation::Unready, TableOperation::Start], true)) {
            $ids[] = $table->ownerId;
        }
        if (in_array($operation, [TableOperation::Start, TableOperation::Settle, TableOperation::Close, TableOperation::Expire], true)) {
            foreach ($table->seats() as $seat) {
                $ids[] = $seat->playerId;
            }
        }
        if ($table->config()->profile === 'blackjack' && in_array($operation, [TableOperation::Start, TableOperation::Settle], true)) {
            $ids[] = HouseAccount::forOwner($table->ownerId);
        }

        return $ids;
    }

    private function movesFunds(Table $table, TableOperation $operation): bool
    {
        if ($table->config()->funding->mode !== TableMode::ProfileReserved) {
            return false;
        }
        if (in_array($operation, [TableOperation::Leave, TableOperation::Close, TableOperation::Expire, TableOperation::Reconnect], true)) {
            return $table->match() === null;
        }

        return in_array($operation, [TableOperation::Join, TableOperation::Ready, TableOperation::Start, TableOperation::Settle], true);
    }
}
