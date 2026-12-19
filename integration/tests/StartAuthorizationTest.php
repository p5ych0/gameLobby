<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Catalog\Visibility;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use RuntimeException;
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

    private function activeGuest(): void
    {
        $this->privateTable();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'start');
        $s->act('holdem-one', $s->first, 'act', ['action' => 'call', 'arguments' => []]);
    }

    private function finishGuestTurn(PlayerContext $guest): void
    {
        $s = $this->scenario;
        $fold = $s->envelope('holdem-one', $guest, 'act', ['action' => 'fold', 'arguments' => []]);
        $terminal = $this->app->commands->execute($guest, $fold);
        self::assertSame('settling', $terminal['engine']['data']['status']);
        self::assertSame($terminal, $this->app->commands->execute($guest, $fold));
        $match = $terminal['engine']['data']['match_id'];
        $this->app->settlements->run($match);
        $this->app->settlements->run($match);
        self::assertSame([], $this->app->cards->runtime->jobs->pending());
        self::assertSame(3020, $s->balance($s->first)->available->units);
        self::assertSame(2980, $s->balance($guest)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForPlay->units);
        self::assertSame(0, $s->balance($guest)->reservedForPlay->units);
    }

    public function testExpiryPreservesOnlyTheFrozenMatchIncludingAControllerHandoff(): void
    {
        $this->activeGuest();
        $this->scenario->add('other', roomId: 'private');
        $this->app = new Application($this->app->unit->connection(), new Clock(2000000010));
        $this->scenario = new Scenario($this->app);
        $s = $this->scenario;
        $actor = $this->app->players->access->current($s->second);
        $id = new ItemId('holdem-one');
        self::assertSame([], $this->app->lobby->views->search($actor));
        $this->reject(fn (): mixed => $this->app->lobby->views->room(new RoomId('private'), $actor), DomainException::class);
        $this->reject(fn (): mixed => $this->app->lobby->views->item(new ItemId('other'), $actor), DomainException::class);
        $actions = $this->app->lobby->commands->actions($id, $actor)->actions;
        self::assertArrayHasKey('act', $actions);
        self::assertArrayNotHasKey('join', $actions);
        $disconnect = $s->envelope('holdem-one', $s->second, 'disconnect');
        $this->app->commands->execute($s->second, $disconnect);
        $replacement = new PlayerContext($s->second->player, 'new-device');
        $new = $this->app->players->access->current($replacement);
        self::assertSame([], $this->app->lobby->views->item($id, $new)->engine->data['game']['structured']['own_cards']);
        $restored = $s->act('holdem-one', $replacement, 'reconnect');
        self::assertCount(2, $restored['engine']['data']['game']['structured']['own_cards']);
        $this->reject(fn (): array => $this->app->commands->execute($s->second, $disconnect), DomainException::class);
        $this->finishGuestTurn($replacement);
        $this->reject(fn (): mixed => $this->app->lobby->views->item($id, $new), DomainException::class);
        $this->reject(fn (): array => $s->act('holdem-one', $replacement, 'join', ['seat' => 5]), DomainException::class);
    }

    public function testRecheckingAnExpiredGuestUsesTheCurrentProfileForParticipation(): void
    {
        $this->activeGuest();
        $app = new Application($this->app->unit->connection(), new Clock(2000000010));
        $guest = $this->scenario->second;
        $actor = $app->players->access->current($guest);
        $id = new ItemId('holdem-one');
        self::assertNotNull($app->lobby->views->item($id, $actor)->engine->data['session_id']);
        $app->players->profiles->changeStatus($guest->player, ProfileStatus::Blocked);
        $this->reject(fn (): mixed => $app->lobby->views->item($id, $app->players->access->current($guest)), DomainException::class);
        $this->reject(fn (): mixed => $app->lobby->views->item($id, $actor), DomainException::class);
    }

    public function testExpiredAccessNeverAllowsAnotherSessionOrBlockedProfile(): void
    {
        $this->activeGuest();
        $this->app = new Application($this->app->unit->connection(), new Clock(2000000011));
        $s = new Scenario($this->app);
        $command = $s->envelope('holdem-one', $s->second, 'disconnect');
        $wrong = new CommandEnvelope($command->id, $command->target, $command->kind, itemRevision: $command->itemRevision,
            engineRevision: $command->engineRevision, sessionId: 'other-session', arguments: $command->arguments);
        $this->reject(fn (): array => $this->app->commands->execute($s->second, $wrong), DomainException::class);
        $this->app->commands->execute($s->second, $command);
        $this->app->players->profiles->changeStatus($s->second->player, ProfileStatus::Blocked);
        $this->reject(fn (): array => $this->app->commands->execute($s->second, $command), DomainException::class);
        $this->reject(fn (): array => $s->act('holdem-one', $s->second, 'reconnect'), DomainException::class);
    }

    public function testRevocationAtomicallyDisconnectsUntilManagedRecovery(): void
    {
        $this->activeGuest();
        $s = $this->scenario;
        $disconnect = $s->envelope('holdem-one', $s->second, 'disconnect');
        $this->app->commands->execute($s->second, $disconnect);
        $s->act('holdem-one', $s->second, 'reconnect');
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->app->unit->faults->arm('before-commit');
        $this->reject(fn (): mixed => $this->roomCommand(CommandKind::Revoke, ['id' => 'guest']), RuntimeException::class);
        self::assertSame($before, $digest->all());
        $this->roomCommand(CommandKind::Revoke, ['id' => 'guest']);
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        self::assertSame(2000000120, $table->seat('1002')->disconnectedUntil);
        $this->reject(fn (): array => $this->app->commands->execute($s->second, $disconnect), DomainException::class);
        $this->reject(fn (): array => $s->act('holdem-one', $s->second, 'reconnect'), DomainException::class);
        $this->app = new Application($this->app->unit->connection(), new Clock(2000000120));
        $this->scenario = new Scenario($this->app);
        $maintenance = new TableMaintenance($this->app->cards->runtime, new CatalogRepository(new PgCatalogStore($this->app->unit)));
        $maintenance->expire(new ItemId('holdem-one'));
        self::assertSame('paused', $this->app->cards->runtime->store->find('table-holdem-one')->status()->value);
        $this->roomCommand(CommandKind::Invite, ['id' => 'recovery', 'playerId' => '1002', 'expiresAt' => 2000000999]);
        $this->scenario->act('holdem-one', $s->second, 'reconnect');
        $this->finishGuestTurn($s->second);
    }

    public function testRevokingOneOfTwoLiveGrantsDoesNotDisconnectTheGuest(): void
    {
        $this->activeGuest();
        $this->roomCommand(CommandKind::Invite, ['id' => 'other', 'playerId' => '1002', 'expiresAt' => 2000000999]);
        $this->roomCommand(CommandKind::Revoke, ['id' => 'guest']);
        self::assertNull($this->app->cards->runtime->store->find('table-holdem-one')->seat('1002')->disconnectedUntil);
        $this->finishGuestTurn($this->scenario->second);
    }

    public function testChangingVisibilityPreservesTheExistingSessionOnly(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->start();
        $s->act('holdem-one', $s->first, 'act', ['action' => 'call', 'arguments' => []]);
        $owner = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $data = $room->policy->toArray();
        $data['visibility'] = 'private';
        $this->app->lobby->rooms->configure($room->id, $room->revision, $owner, RoomPolicy::fromArray($data));
        $actor = $this->app->players->access->current($s->second);
        self::assertSame([], $this->app->lobby->views->rooms($actor));
        $this->finishGuestTurn($s->second);
        $this->reject(fn (): array => $s->act('holdem-one', $s->second, 'join', ['seat' => 5]), DomainException::class);
    }
}
