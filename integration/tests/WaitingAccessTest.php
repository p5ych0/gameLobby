<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Storage\RecordKind;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class WaitingAccessTest extends RaceTestCase
{
    private const DEADLINE = 2000000010;

    private function makePrivate(): void
    {
        $owner = $this->app->players->access->current($this->scenario->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $policy = $room->policy->toArray();
        $policy['visibility'] = 'private';
        $this->app->lobby->rooms->configure($room->id, $room->revision, $owner, RoomPolicy::fromArray($policy));
    }

    private function grant(string $id, bool $revoke = false): void
    {
        $owner = $this->scenario->first;
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $this->app->players->access->current($owner));
        $kind = $revoke ? CommandKind::Revoke : CommandKind::Invite;
        $args = $revoke ? ['id' => $id] : ['id' => $id, 'playerId' => '1002', 'expiresAt' => self::DEADLINE];
        $this->app->commands->execute($owner, new CommandEnvelope(new OperationId('grant-'.$room->revision), 'mixed',
            $kind, roomRevision: $room->revision, arguments: $args));
    }

    private function privateTable(string $mode = 'profile_reserved'): void
    {
        $s = $this->scenario;
        $s->seed();
        $this->makePrivate();
        $this->grant('guest');
        $s->add(fields: ['buyInChips' => 600, 'hands' => 1, 'mode' => $mode]);
        $s->open();
        $this->ready();
        self::assertSame($mode, $this->app->cards->runtime->store->find('table-holdem-one')->config()->funding->mode->value);
    }

    private function expire(int $time): void
    {
        $app = new Application($this->app->unit->connection(), new Clock($time));
        $maintenance = new TableMaintenance($app->cards->runtime, new CatalogRepository(new PgCatalogStore($app->unit)));
        $maintenance->expire(new ItemId('holdem-one'));
    }

    public static function modes(): iterable
    {
        foreach (['practice', 'profile_reserved'] as $mode) {
            yield $mode.' expiry' => [$mode, false];
            yield $mode.' revocation' => [$mode, true];
        }
    }

    #[DataProvider('modes')]
    public function testWaitingReleasePreservesTheOtherHoldAndIsIdempotent(string $mode, bool $revoke): void
    {
        $this->privateTable($mode);
        $s = $this->scenario;
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->expire(self::DEADLINE - 1);
        self::assertSame($before, $digest->all());
        if ($revoke) {
            $this->grant('guest', true);
        }
        $time = $revoke ? self::DEADLINE - 1 : self::DEADLINE;
        $this->expire($time);
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        self::assertNull($table->seat('1002'));
        self::assertFalse($table->seat('1001')->ready);
        self::assertSame(3000, $s->balance($s->second)->available->units);
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
        self::assertSame($mode === 'practice' ? 0 : 1200, $s->balance($s->first)->reservedForPlay->units);
        $reserves = array_column($this->app->players->store->scan(RecordKind::Reserve), 'state');
        self::assertEqualsCanonicalizing($mode === 'practice' ? [] : ['held', 'released'], $reserves);
        $clean = $digest->all();
        $this->expire($time);
        self::assertSame($clean, $digest->all());
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testAnotherGrantOrManagementClaimKeepsTheSeat(): void
    {
        $this->privateTable();
        $this->grant('other');
        $this->grant('guest', true);
        $this->expire(self::DEADLINE - 1);
        $store = $this->app->cards->runtime->store;
        self::assertTrue($store->find('table-holdem-one')->seat('1002')->ready);
        $this->app->players->access->assign($this->scenario->second->player, ['managedRooms' => ['mixed']]);
        $this->expire(self::DEADLINE);
        self::assertTrue($store->find('table-holdem-one')->seat('1002')->ready);
        $this->app->players->access->assign($this->scenario->second->player, []);
        $this->expire(self::DEADLINE);
        self::assertNull($store->find('table-holdem-one')->seat('1002'));
    }

    public function testPrivateVisibilityChangeCleansUpWithoutRequiringAnInvitationRecord(): void
    {
        $this->table();
        $this->ready();
        $this->makePrivate();
        $this->expire(self::DEADLINE);
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        self::assertNull($table->seat('1002'));
        self::assertFalse($table->seat('1001')->ready);
        $guest = $this->app->players->access->current($this->scenario->second);
        $this->reject(fn (): mixed => $this->app->lobby->views->item(new ItemId('holdem-one'), $guest), DomainException::class);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testAStoredWaitingReceiptDoesNotBypassTheLostGrant(): void
    {
        $this->privateTable();
        $s = $this->scenario;
        $command = $s->envelope('holdem-one', $s->second, 'unready');
        $this->app->commands->execute($s->second, $command);
        $this->grant('guest', true);
        $replay = fn (): array => $this->app->commands->execute($s->second, $command);
        $this->reject($replay, DomainException::class);
        $this->expire(self::DEADLINE - 1);
        $this->reject($replay, DomainException::class);
        self::assertNull($this->app->cards->runtime->store->find('table-holdem-one')->seat('1002'));
    }

    public function testMaintenanceAtInvitationExpiryPreservesAnActiveMatch(): void
    {
        $this->privateTable();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'start');
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->expire(self::DEADLINE);
        self::assertSame($before, $digest->all());
        self::assertCount(2, $this->app->cards->runtime->store->find('table-holdem-one')->seats());
    }

    public function testCleanupRollsBackWithTheGuestRefundThenTwoWorkersReleaseItOnce(): void
    {
        $this->privateTable();
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->grant('guest', true);
        self::assertNotSame($before, $digest->all());
        $revoked = $digest->all();
        $maintenance = new TableMaintenance($this->app->cards->runtime, new CatalogRepository(new PgCatalogStore($this->app->unit)));
        $this->app->unit->faults->arm('before-commit');
        $this->reject(fn (): mixed => $maintenance->expire(new ItemId('holdem-one')), RuntimeException::class);
        self::assertSame($revoked, $digest->all());
        $task = ['kind' => 'expire', 'itemId' => 'holdem-one', 'time' => self::DEADLINE - 1];
        $this->successes((new RaceRunner())->run($task, $task), 2);
        self::assertSame(3000, $this->scenario->balance($this->scenario->second)->available->units);
        self::assertSame(1800, $this->scenario->balance($this->scenario->first)->available->units);
        self::assertCount(5, $this->app->players->store->scan(RecordKind::Journal));
        self::assertSame(1, $this->countRows('table_seats'));
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testExpiryAndStartRaceEitherReleasesOrKeepsTheFrozenRoster(): void
    {
        $this->privateTable();
        $s = $this->scenario;
        $start = $s->envelope('holdem-one', $s->first, 'start');
        $task = ['kind' => 'expire', 'itemId' => 'holdem-one', 'time' => self::DEADLINE];
        $results = (new RaceRunner())->run($this->command($start, $s->first, self::DEADLINE - 1), $task);
        self::assertTrue($results[1]['ok']);
        self::assertContains($results[0]['type'] ?? null, [null, DomainException::class]);
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        self::assertSame($results[0]['ok'], $table->match() !== null);
        self::assertSame($results[0]['ok'], $table->seat('1002') !== null);
        self::assertSame($results[0]['ok'] ? 1200 : 0, $s->balance($s->second)->reservedForPlay->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }
}
