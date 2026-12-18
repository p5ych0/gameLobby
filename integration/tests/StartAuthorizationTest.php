<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Catalog\Visibility;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use PHPUnit\Framework\Attributes\DataProvider;

final class StartAuthorizationTest extends IntegrationTestCase
{
    private function privateTable(): void
    {
        $s = $this->scenario;
        $s->seed();
        $base = (new CatalogRepository(new PgCatalogStore($this->app->unit)))->room(new RoomId('mixed'))->policy;
        $policy = new RoomPolicy('private', Visibility::Private, $base->quota, $base->engines, $base->required);
        $this->app->lobby->rooms->create(new RoomId('private'), new LobbyId('demo-lobby'), 'Private funded games', $policy,
            $this->app->players->access->current($s->first));
        $s->add(roomId: 'private');
        $this->roomCommand(CommandKind::Invite, ['id' => 'guest', 'playerId' => '1002', 'expiresAt' => 2000000010]);
        $s->open('private');
        $this->ready();
    }

    private function roomCommand(CommandKind $kind, array $arguments): void
    {
        $room = $this->app->lobby->views->room(new RoomId('private'), $this->app->players->access->current($this->scenario->first));
        $this->app->commands->execute($this->scenario->first, new CommandEnvelope(new OperationId('room-'.$room->revision), 'private',
            $kind, roomRevision: $room->revision, arguments: $arguments));
    }

    #[DataProvider('lostAccess')]
    public function testEveryParticipantMustStillHaveRoomAccessWithoutPartialActivation(string $reason): void
    {
        $this->privateTable();
        if ($reason === 'revoked') {
            $this->roomCommand(CommandKind::Revoke, ['id' => 'guest']);
        } else {
            $this->app = new Application($this->app->unit->connection(), new Clock(2000000010));
            $this->scenario = new Scenario($this->app);
        }
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->reject(fn (): array => $this->scenario->act('holdem-one', $this->scenario->first, 'start'), DomainException::class);
        self::assertSame($before, $digest->all());
        self::assertNull($this->app->cards->runtime->store->find('table-holdem-one')->match());
        self::assertSame([], $this->app->cards->runtime->jobs->pending());
        self::assertSame(1800, $this->scenario->balance($this->scenario->first)->available->units);
        self::assertSame(1800, $this->scenario->balance($this->scenario->second)->available->units);
    }

    #[DataProvider('lostAccess')]
    public function testCommittedStartReceiptSurvivesLaterGuestAccessChanges(string $reason): void
    {
        $this->privateTable();
        $command = $this->scenario->envelope('holdem-one', $this->scenario->first, 'start', commandId: 'repeat-start');
        $receipt = $this->app->commands->execute($this->scenario->first, $command);
        if ($reason === 'revoked') {
            $this->roomCommand(CommandKind::Revoke, ['id' => 'guest']);
        } else {
            $this->app = new Application($this->app->unit->connection(), new Clock(2000000010));
            $this->scenario = new Scenario($this->app);
        }
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        self::assertSame($receipt, $this->app->commands->execute($this->scenario->first, $command));
        self::assertSame($before, $digest->all());
    }

    public static function lostAccess(): array
    {
        return [['revoked'], ['expired']];
    }

    public function testUnseatedOwnerCanStartCurrentlyAuthorizedParticipants(): void
    {
        $this->privateTable();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'leave');
        $third = new PlayerContext(new PlayerId('1003'), 'third');
        $s->player($third, 'Claire', 1500);
        $this->roomCommand(CommandKind::Invite, ['id' => 'third', 'playerId' => '1003', 'expiresAt' => 2000000010]);
        $s->act('holdem-one', $third, 'join', ['seat' => 2]);
        $s->act('holdem-one', $third, 'ready');
        $s->act('holdem-one', $s->second, 'ready');
        $s->act('holdem-one', $s->first, 'start');
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        self::assertNull($table->seat($s->first->player->value));
        self::assertNotNull($table->match());
        self::assertSame(3000, $s->balance($s->first)->available->units);
    }

    public function testOwnerAndCurrentlyInvitedGuestCanStart(): void
    {
        $this->privateTable();
        $this->scenario->act('holdem-one', $this->scenario->first, 'start');
        self::assertNotNull($this->app->cards->runtime->store->find('table-holdem-one')->match());
    }
}
