<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Player;

use DomainException;
use P5ych0\CardGames\Table\Seat;
use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\TableActor;
use P5ych0\CardGames\Table\TableOperation;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\PgTableStore;
use P5ych0\GameIntegration\Storage\Sql;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Access\RoomAccess;
use P5ych0\GameLobby\Catalog\ItemStatus;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;

/** Read eligibility for a projection and repeat it under the start transaction's locks. */
final readonly class RosterAccess
{
    public function __construct(private PgTableStore $tables, private HostAccess $access, private Clock $clock,
        private CardLocks $locks, private CardFunding $funding, public CardAdmission $admission)
    {
    }

    /** @return array{AccessContext, TableActor} One projection only, including when the viewer owns the table. */
    public function viewer(AccessContext $actor): array
    {
        if (!$actor->profileActive) {
            return [AccessContext::spectator(), TableActor::system()];
        }
        $player = new PlayerContext(new PlayerId($actor->requirePlayer()), $actor->controllerId);
        [$current, $profile] = $this->access->currentWithProfile($player);

        return [$current, TableActor::authenticated($current->playerId, $current->controllerId, $profile->displayName)];
    }

    public function canPrepare(Table $table, TableActor $player): bool
    {
        if ($player->isSystem()) {
            return false;
        }
        $current = $this->access->current(new PlayerContext(new PlayerId($player->playerId), $player->controllerId));

        return $this->permitsPreparation($table, $current, $this->admission->starterAvailable($table, $current));
    }

    public function permitsPreparation(Table $table, AccessContext $actor, bool $starterAvailable): bool
    {
        if (!$starterAvailable || !$actor->profileActive) {
            return false;
        }
        $room = $this->admittingRoom($table);

        return $room !== null && (new RoomAccess())->visible($room, $actor, $this->clock->now());
    }

    public function canStart(Table $table, ?AccessContext $viewer = null): bool
    {
        $room = $this->admittingRoom($table);

        return $room !== null && $this->admitted($table, $room, $viewer);
    }

    private function admittingRoom(Table $table): ?Room
    {
        $row = (new Sql($this->tables->transaction()))->one("SELECT r.document, i.status, i.accepting
            FROM catalog_records i JOIN catalog_records r ON r.kind = 'room' AND r.id = i.room_id
            WHERE i.kind = 'item' AND i.engine_id = 'cards' AND i.instance_id = ?", [$table->id]);
        if ($row === null) {
            return null;
        }
        $room = Room::fromArray(json_decode($row['document'], true, 64, JSON_THROW_ON_ERROR));

        return ItemStatus::from($row['status'])->admits($room->status, $row['accepting']) ? $room : null;
    }

    public function require(InstanceId $id, Room $room): void
    {
        $table = $this->tables->find($id->value);
        $this->locks->acquire($table, $table->ownerId, TableOperation::Start);
        if (!$this->admitted($table, $room)) {
            throw new DomainException('Start requires an admitted roster and sufficient house funding.');
        }
    }

    private function admitted(Table $table, Room $room, ?AccessContext $viewer = null): bool
    {
        foreach ($table->seats() as $seat) {
            if (!$this->visible($room, $seat, requireActive: true, viewer: $viewer)) {
                return false;
            }
        }

        return $this->funding->canFundHouse($table);
    }

    public function visible(Room $room, Seat $seat, bool $requireActive = false, ?AccessContext $viewer = null): bool
    {
        $actor = $viewer?->playerId === $seat->playerId && $viewer->controllerId === $seat->controllerId
            ? $viewer
            : $this->access->current(new PlayerContext(new PlayerId($seat->playerId), $seat->controllerId));

        return (!$requireActive || $actor->profileActive) && (new RoomAccess())->visible($room, $actor, $this->clock->now());
    }
}
