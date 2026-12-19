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
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Funds\ReservationState;
use P5ych0\GamePlayer\Funds\ReserveRepository;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\ReservationId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use PHPUnit\Framework\Attributes\DataProvider;

final class FundedTableBoundaryTest extends IntegrationTestCase
{
    public static function deadlines(): array
    {
        return [[119, 1800, 1], [120, 3000, 0], [121, 3000, 0], [599, 3000, 0], [600, 3000, 0]];
    }

    #[DataProvider('deadlines')]
    public function testWaitingDisconnectReleasesAtItsOwnDeadline(int $seconds, int $available, int $seats): void
    {
        $this->table();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'join', ['seat' => 2]);
        $s->act('holdem-one', $s->first, 'disconnect');
        self::assertSame(1200, $s->balance($s->first)->reservedForPlay->units);
        $app = new Application($this->app->unit->connection(), new Clock(2000000000 + $seconds));
        $later = new Scenario($app);
        $actor = $app->players->access->current($later->first);
        $actions = $app->lobby->commands->actions(new ItemId('holdem-one'), $actor)->actions;
        self::assertArrayHasKey('reconnect', $actions);
        self::assertArrayNotHasKey('leave', $actions);
        $maintenance = new TableMaintenance($app->cards->runtime, new CatalogRepository(new PgCatalogStore($app->unit)));
        $digest = new DatabaseDigest($app->unit->connection());
        for ($i = 0; $i < 2; ++$i) {
            $before = $digest->all();
            $maintenance->expire(new ItemId('holdem-one'));
            self::assertCount($seats, $app->cards->runtime->store->find('table-holdem-one')->seats());
            self::assertSame($available, $later->balance($later->first)->available->units);
            self::assertSame(3000 - $available, $later->balance($later->first)->reservedForPlay->units);
            if ($seconds < 120 || $i > 0) {
                self::assertSame($before, $digest->all());
            }
        }
        (new LedgerAudit($app->players->store))->verify();
    }

    #[DataProvider('deadlines')]
    public function testReconnectCannotEraseAnExpiredDeadline(int $seconds, int $available, int $seats): void
    {
        $this->table();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'join', ['seat' => 2]);
        $s->act('holdem-one', $s->first, 'disconnect');
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        $reserve = new ReservationId($table->seat('1001')->reservation->request->id);
        $app = new Application($this->app->unit->connection(), new Clock(2000000000 + $seconds));
        $later = new Scenario($app);
        $replacement = new PlayerContext($later->first->player, 'replacement');
        $command = $later->envelope('holdem-one', $replacement, 'reconnect');
        $result = $app->commands->execute($replacement, $command);
        self::assertSame($result, $app->commands->execute($replacement, $command));
        self::assertCount($seats, $app->cards->runtime->store->find('table-holdem-one')->seats());
        self::assertSame($available, $later->balance($replacement)->available->units);
        self::assertSame(3000 - $available, $later->balance($replacement)->reservedForPlay->units);
        $expected = match (true) {
            $seconds < 120 => ReservationState::Held,
            $seconds < 600 => ReservationState::Released,
            default => ReservationState::Expired,
        };
        self::assertSame($expected, (new ReserveRepository($app->players->store))->get($reserve)->state);
        (new LedgerAudit($app->players->store))->verify();
    }

    public function testTimeoutOnlyTargetsTheCardPlacementEvenWithMatchingInstanceIds(): void
    {
        $this->table();
        $s = $this->scenario;
        $owner = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $this->app->commands->execute($s->first, new CommandEnvelope(new OperationId('add-slot'),
            'mixed', CommandKind::AddItem, roomRevision: $room->revision, arguments: ['itemId' => 'other',
                'instanceId' => 'table-holdem-one', 'spec' => (new ItemSpec('slot', 'classic', []))->toArray()]));
        $s->act('holdem-one', $s->first, 'join', ['seat' => 2]);
        $later = new Application($this->app->unit->connection(), new Clock(2000000600));
        $maintenance = new TableMaintenance($later->cards->runtime, new CatalogRepository(new PgCatalogStore($later->unit)));
        $digest = new DatabaseDigest($later->unit->connection());
        $before = $digest->all();
        $this->reject(fn (): mixed => $maintenance->expire(new ItemId('other')), DomainException::class);
        self::assertSame($before, $digest->all());
        $maintenance->expire(new ItemId('holdem-one'));
        self::assertCount(0, $later->cards->runtime->store->find('table-holdem-one')->seats());
        self::assertSame(3000, (new Scenario($later))->balance($s->first)->available->units);
    }

    public function testDeferredTermsAndCloseCannotPreventSettlement(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->start();
        $id = new ItemId('holdem-one');
        $actor = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $actor);
        $item = $this->app->lobby->views->item($id, $actor);
        $next = new ItemSpec('cards', 'holdem', ['buyInChips' => 700, 'hands' => 1]);
        $this->app->commands->execute($s->first, new CommandEnvelope(new OperationId('defer-terms'),
            'holdem-one', CommandKind::ConfigureItem, roomRevision: $room->revision, itemRevision: $item->revision,
            arguments: ['spec' => $next->toArray()]));
        $actions = $this->app->lobby->commands->actions($id, $actor)->actions;
        if (isset($actions['close'])) {
            try {
                $s->act('holdem-one', $s->first, 'close');
            } catch (DomainException) {
                // Refusal is valid for the last mandatory table. Its active match must still finish.
                self::assertFalse($this->app->cards->runtime->store->find('table-holdem-one')->draining());
            }
        }
        $terminal = $s->act('holdem-one', $s->first, 'act', ['action' => 'fold', 'arguments' => []]);
        $match = $terminal['engine']['data']['match_id'];
        self::assertSame([$match], $this->app->cards->runtime->jobs->pending());
        $this->app->settlements->run($match);
        $this->app->settlements->run($match);
        self::assertSame([], $this->app->cards->runtime->jobs->pending());
        self::assertSame(2990, $s->balance($s->first)->available->units);
        self::assertSame(3010, $s->balance($s->second)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForPlay->units);
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }
}
