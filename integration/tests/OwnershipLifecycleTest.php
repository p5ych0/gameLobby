<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\CardGames\Table\HouseAccount;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use RuntimeException;

final class OwnershipLifecycleTest extends RaceTestCase
{
    private function closeRoom(): void
    {
        $actor = $this->app->players->access->current($this->scenario->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $actor);
        $this->app->lobby->rooms->close($room->id, $room->revision, $actor);
    }

    public function testClosingOwnerRequiresFinalRoomAndIndependentHouseRelease(): void
    {
        $s = $this->scenario;
        $s->seed(0);
        $bank = new PlayerContext(new PlayerId(HouseAccount::forOwner($s->first->player->value)), 'treasury');
        $s->player($bank, 'Bank', 0);
        $profiles = $this->app->players->profiles;
        $close = fn (): mixed => $profiles->changeStatus($s->first->player, ProfileStatus::Closed);
        $this->reject($close, DomainException::class);
        $s->add();
        $s->add('banked', profile: 'blackjack', fields: ['hands' => 1, 'bankChips' => 500]);
        $s->open();
        $this->reject(fn (): mixed => $profiles->changeStatus($bank->player, ProfileStatus::Closed), DomainException::class);
        $stale = $this->app->players->access->current($s->first);
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->app->unit->faults->arm('before-commit');
        $this->reject(fn (): mixed => $this->closeRoom(), RuntimeException::class);
        self::assertSame($before, $digest->all());
        $this->reject($close, DomainException::class);
        $this->closeRoom();
        $profiles->changeStatus($bank->player, ProfileStatus::Closed);
        $close();
        $app = new Application((new Connection())->open(), $this->app->clock);
        $app->players->profiles->changeStatus($s->first->player, ProfileStatus::Closed);
        self::assertSame(ProfileStatus::Closed, $app->players->profiles->get($bank->player)->status);
        self::assertSame(ProfileStatus::Closed, $app->players->profiles->get($s->first->player)->status);
        $this->reject(fn (): mixed => $app->lobby->rooms->createLobby(new LobbyId('another'), 'Lobby', $stale), DomainException::class);
        $this->reject(fn (): mixed => $s->room('friends'), DomainException::class);
    }

    public function testUnfinishedNonCardRoundCanDrainWithoutItsOwnerPlaying(): void
    {
        $this->table(0);
        $s = $this->scenario;
        $s->add('slot', 'slot', 'classic', []);
        $s->act('slot', $s->second, 'spin', ['stake' => 2]);
        $this->closeRoom();
        $profiles = $this->app->players->profiles;
        $this->reject(fn (): mixed => $profiles->changeStatus($s->first->player, ProfileStatus::Closed), DomainException::class);
        $s->act('slot', $s->second, 'collect');
        $profiles->changeStatus($s->first->player, ProfileStatus::Closed);
        self::assertSame(ProfileStatus::Closed, $profiles->get($s->first->player)->status);
    }

    public function testRoomCreationAndClosureRaceShareTheProfileLock(): void
    {
        $s = $this->scenario;
        $s->seed(0);
        $this->closeRoom();
        $results = (new RaceRunner())->run(['kind' => 'create-room', 'room' => 'friends'], ['kind' => 'status', 'status' => 'closed']);
        $this->successes($results, 1);
        self::assertSame(DomainException::class, $results[$results[0]['ok'] ? 1 : 0]['type']);
        $actor = $this->app->players->access->current($s->first);
        self::assertSame($results[0]['ok'], $actor->profileActive);
        self::assertCount($results[0]['ok'] ? 2 : 1, $this->app->lobby->views->rooms($actor));
    }

    public function testDelegatedManagerCanCloseWithoutAbandoningTheOwnersTables(): void
    {
        $this->table(0);
        $s = $this->scenario;
        $players = $this->app->players;
        $claims = ['managedRooms' => ['mixed']];
        $players->access->assign($s->second->player, $claims);
        $delegate = $players->access->current($s->second);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $delegate);
        $pause = new CommandEnvelope(new OperationId('pause'), 'mixed', CommandKind::PauseRoom, roomRevision: $room->revision);
        $this->app->commands->execute($s->second, $pause);
        $players->profiles->changeStatus($s->second->player, ProfileStatus::Closed);
        self::assertSame([], $players->access->current($s->second)->managedRooms());
        $this->reject(fn (): mixed => $players->access->assign($s->second->player, $claims), DomainException::class);
        $this->reject(fn (): mixed => $this->app->commands->execute($s->second, $pause), DomainException::class);
        $this->reject(fn (): mixed => $players->profiles->changeStatus($s->first->player, ProfileStatus::Closed), DomainException::class);
        $this->closeRoom();
        $players->profiles->changeStatus($s->first->player, ProfileStatus::Closed);
        self::assertSame(ProfileStatus::Closed, $players->profiles->get($s->first->player)->status);
    }
}
