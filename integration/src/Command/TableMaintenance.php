<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

use DomainException;
use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\TableActor;
use P5ych0\CardGames\Table\TableCommand;
use P5ych0\CardGames\Table\TableOperation;
use P5ych0\CardGames\Table\TableStatus;
use P5ych0\GameIntegration\Cards\CardRuntime;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Catalog\Visibility;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameLobby\Storage\RecordKind;

final readonly class TableMaintenance
{
    public function __construct(private CardRuntime $cards, private CatalogRepository $catalogue)
    {
    }

    public function expire(ItemId $id): void
    {
        $this->cards->unit->run(function () use ($id): void {
            $item = $this->catalogue->item($id);
            $this->catalogue->store->lock(RecordKind::Room, $item->roomId->value, true);
            $this->catalogue->store->lock(RecordKind::Item, $id->value);
            $item = $this->catalogue->item($id);
            if ($item->terms->spec->engineId !== 'cards') {
                throw new DomainException('Card maintenance requires a card table.');
            }
            $table = $this->cards->store->find($item->instanceId->value);
            $room = $table->status() === TableStatus::Waiting && $table->seats() !== []
                ? $this->catalogue->room($item->roomId) : null;
            if ($room?->policy->visibility === Visibility::Private) {
                if (!$this->releasePrivateSeats($table, $room)) {
                    return;
                }
            } elseif ($table->expiryDue($this->cards->clock->now())) {
                $this->cards->locks->acquire($table, operation: TableOperation::Expire);
                $this->cards->tables->execute(new TableCommand($table->id, $table->revision(), TableOperation::Expire), TableActor::system());
                $this->cards->jobs->schedule($this->cards->store->find($table->id));
            } else {
                return;
            }
            $this->catalogue->saveItem($item->revise($item->status, $item->accepting, pending: $item->pending), $item->revision);
        });
    }

    private function releasePrivateSeats(Table $table, Room $room): bool
    {
        $this->cards->locks->acquire($table, operation: TableOperation::Expire);
        $players = [];
        $now = $this->cards->clock->now();
        foreach ($table->seats() as $seat) {
            if ($seat->waitingExpiry($now) !== null || !$this->cards->rosterAccess->visible($room, $seat)) {
                $players[] = $seat->playerId;
            }
        }
        if ($players === []) {
            return false;
        }
        $this->cards->tables->releaseWaitingSeats($table->id, $table->revision(), TableActor::system(), ...$players);

        return true;
    }
}
