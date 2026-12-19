<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\PolicyViolation;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class ProfileLifecycleTest extends RaceTestCase
{
    private function maintain(): void
    {
        $maintenance = new TableMaintenance($this->app->cards->runtime, new CatalogRepository(new PgCatalogStore($this->app->unit)));
        $maintenance->expire(new ItemId('holdem-one'));
    }

    public static function inactive(): array
    {
        return [[ProfileStatus::Blocked], [ProfileStatus::Closed]];
    }

    #[DataProvider('inactive')]
    public function testPublicWaitingSeatLosesStartAndReleasesOnlyItsOwnHold(ProfileStatus $status): void
    {
        $this->table();
        $this->ready();
        $s = $this->scenario;
        $profiles = $this->app->players->profiles;
        if ($status === ProfileStatus::Closed) {
            $this->reject(fn (): mixed => $profiles->changeStatus($s->second->player, $status), DomainException::class);
            self::assertSame(1200, $s->balance($s->second)->reservedForPlay->units);
        }
        $profiles->changeStatus($s->second->player, ProfileStatus::Blocked);
        $owner = $this->app->players->access->current($s->first);
        $id = new ItemId('holdem-one');
        self::assertNotContains('start', $this->app->lobby->views->item($id, $owner)->engine->data['actions']);
        self::assertArrayNotHasKey('start', $this->app->lobby->commands->actions($id, $owner)->actions);
        $this->reject(fn (): array => $s->act($id->value, $s->first, 'start'), DomainException::class);
        $this->maintain();
        $this->maintain();
        self::assertSame(1, $this->countRows('table_seats'));
        self::assertSame(3000, $s->balance($s->second)->available->units);
        self::assertSame(1200, $s->balance($s->first)->reservedForPlay->units);
        if ($status === ProfileStatus::Closed) {
            $profiles->changeStatus($s->second->player, ProfileStatus::Active);
            $this->app->players->worker->dispatch($s->withdraw($s->second, 1500, 'withdraw-guest')->id);
            $profiles->changeStatus($s->second->player, $status);
        }
        self::assertSame($status, $profiles->get($s->second->player)->status);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testBlockRollsBackDisconnectAndDuplicateWorkersKeepOneDeadline(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->start();
        $this->app->players->profiles->changeStatus($s->first->player, ProfileStatus::Blocked);
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->app->unit->faults->arm('before-commit');
        $this->reject(fn (): mixed => $this->maintain(), RuntimeException::class);
        self::assertSame($before, $digest->all());
        $task = ['kind' => 'expire', 'itemId' => 'holdem-one'];
        $this->successes((new RaceRunner())->run($task, $task), 2);
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        self::assertSame(2000000120, $table->seat('1001')->disconnectedUntil);
        $before = $digest->all();
        $this->reject(fn (): array => $s->act('holdem-one', $s->first, 'reconnect'), DomainException::class);
        self::assertSame($before, $digest->all());
        self::assertSame(1200, $s->balance($s->first)->reservedForPlay->units);
    }

    public function testCloseRacingStartCannotLeaveAClosedParticipantInPlay(): void
    {
        $this->table();
        $this->ready();
        $s = $this->scenario;
        $start = $s->envelope('holdem-one', $s->first, 'start');
        $close = ['kind' => 'status', 'status' => 'closed', 'player' => '1002'];
        $results = (new RaceRunner())->run($this->command($start, $s->first), $close);
        $this->successes($results, 1);
        $this->maintain();
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        self::assertSame($results[0]['ok'], $table->match() !== null);
        self::assertSame($results[1]['ok'], $table->seat('1002') === null);
        self::assertSame($results[1]['ok'], $this->app->players->profiles->get($s->second->player)->status === ProfileStatus::Closed);
        self::assertSame($results[0]['ok'] ? 1200 : 0, $s->balance($s->second)->reservedForPlay->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testBlockedOwnerCanBePaidButCannotCloseBeforeSettlement(): void
    {
        $this->table();
        $s = $this->scenario;
        $match = $this->finish();
        $profiles = $this->app->players->profiles;
        $profiles->changeStatus($s->first->player, ProfileStatus::Blocked);
        $this->reject(fn (): mixed => $profiles->changeStatus($s->first->player, ProfileStatus::Closed), DomainException::class);
        $this->maintain();
        $close = ['kind' => 'status', 'status' => 'closed', 'player' => '1001'];
        $results = (new RaceRunner())->run(['kind' => 'settle', 'matchId' => $match], $close);
        self::assertTrue($results[0]['ok']);
        self::assertFalse($results[1]['ok']);
        self::assertSame(DomainException::class, $results[1]['type']);
        $this->app->settlements->run($match);
        self::assertCount(1, $this->app->players->store->scan(RecordKind::Settlement));
        self::assertSame(2990, $s->balance($s->first)->available->units);
        self::assertSame(3010, $s->balance($s->second)->available->units);
        $profiles->changeStatus($s->first->player, ProfileStatus::Active);
        $owner = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $this->app->lobby->rooms->close($room->id, $room->revision, $owner);
        $this->app->players->worker->dispatch($s->withdraw($s->first, 1495, 'withdraw-owner')->id);
        $profiles->changeStatus($s->first->player, ProfileStatus::Closed);
        $this->reject(fn (): mixed => $profiles->changeStatus($s->first->player, ProfileStatus::Active), DomainException::class);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public static function concurrentCommands(): array
    {
        return [['reconnect'], ['act']];
    }

    #[DataProvider('concurrentCommands')]
    public function testBlockRacingReconnectionOrFinalMoveNeverRefundsTheMatch(string $action): void
    {
        $this->table();
        $s = $this->scenario;
        $match = $s->start()['engine']['data']['match_id'];
        $args = [];
        if ($action === 'reconnect') {
            $s->act('holdem-one', $s->first, 'disconnect');
        } else {
            $args = ['action' => 'fold', 'arguments' => []];
        }
        $command = $s->envelope('holdem-one', $s->first, $action, $args);
        $block = ['kind' => 'status', 'status' => 'blocked', 'player' => '1001'];
        $results = (new RaceRunner())->run($block, $this->command($command, $s->first));
        self::assertTrue($results[0]['ok']);
        self::assertContains($results[1]['type'] ?? null, [null, DomainException::class, PolicyViolation::class]);
        $this->maintain();
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        self::assertSame(1200, $s->balance($s->first)->reservedForPlay->units);
        if ($table->settlement() === null) {
            self::assertNotNull($table->seat('1001')->disconnectedUntil);
            $this->app->players->profiles->changeStatus($s->first->player, ProfileStatus::Active);
            $s->act('holdem-one', $s->first, 'reconnect');
            $s->act('holdem-one', $s->first, 'act', ['action' => 'fold', 'arguments' => []]);
        }
        $this->app->settlements->run($match);
        self::assertSame(2990, $s->balance($s->first)->available->units);
        self::assertSame(3010, $s->balance($s->second)->available->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }
}
