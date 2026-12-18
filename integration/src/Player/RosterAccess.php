<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Player;

use P5ych0\CardGames\Table\TableOperation;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\PgTableStore;
use P5ych0\GameLobby\Access\RoomAccess;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;

/** Called under the room and item locks, before any match reservation is activated. */
final readonly class RosterAccess
{
    public function __construct(private PgTableStore $tables, private HostAccess $access, private Clock $clock, private CardLocks $locks)
    {
    }

    public function require(InstanceId $id, Room $room): void
    {
        $table = $this->tables->find($id->value);
        $this->locks->acquire($table, $table->ownerId, TableOperation::Start);
        foreach ($table->seats() as $seat) {
            $actor = $this->access->current(new PlayerContext(new PlayerId($seat->playerId), $seat->controllerId));
            (new RoomAccess())->requireView($room, $actor, $this->clock->now());
        }
    }
}
