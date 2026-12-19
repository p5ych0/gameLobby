<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

use P5ych0\CardGames\Table\TableMode;
use P5ych0\GameIntegration\Cards\CardRuntime;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\GameLobby\Catalog\RoomItem;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameLobby\Storage\RecordKind as CatalogKind;
use P5ych0\GamePlayer\Funds\AccountKey;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Storage\RecordKind as PlayerKind;

/** Prelock the full write set before a room operation releases holds at multiple tables. */
final readonly class RoomOperationLocks
{
    public function __construct(private CatalogRepository $catalogue, private CardRuntime $cards, private PgPlayerStore $players)
    {
    }

    public function acquire(RoomId $roomId, bool $releasesHolds): void
    {
        $items = $this->catalogue->items($roomId);
        usort($items, static fn (RoomItem $left, RoomItem $right): int => strcmp($left->id->value, $right->id->value));
        foreach ($items as $item) {
            $this->catalogue->store->lock(CatalogKind::Item, $item->id->value);
        }
        $tables = [];
        foreach ($items as $item) {
            if ($item->terms->spec->engineId === 'cards') {
                $tables[] = $item->instanceId->value;
            }
        }
        sort($tables, SORT_STRING);
        foreach ($tables as $id) {
            $this->cards->unit->lock('table', $id);
        }
        if ($releasesHolds) {
            $this->accounts($tables);
        }
    }

    private function accounts(array $ids): void
    {
        $keys = [];
        $profiles = [];
        foreach ($ids as $id) {
            $table = $this->cards->store->find($id);
            if ($table->match() !== null) {
                continue;
            }
            foreach ($table->seats() as $seat) {
                $profiles[] = $seat->playerId;
                // Nested table operations lock unconfirmed seats too, before touching profiles.
                if ($table->config()->funding->mode === TableMode::ProfileReserved) {
                    $keys[] = (new AccountKey(new PlayerId($seat->playerId), new AssetId('CHIP')))->value;
                }
            }
        }
        $this->players->lock(PlayerKind::Account, array_values(array_unique($keys)));
        $this->players->lock(PlayerKind::Profile, array_values(array_unique($profiles)));
    }
}
