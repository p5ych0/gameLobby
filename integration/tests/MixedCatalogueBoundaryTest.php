<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\MixedListingCounter;
use P5ych0\GameIntegration\Tests\Support\MixedListingStatement;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Catalog\PlacementView;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GamePlayer\Identity\OperationId;
use PDO;
use PDOStatement;

final class MixedCatalogueBoundaryTest extends RaceTestCase
{
    private const string INSTANCE = 'table-holdem-one';
    private const int IDLE_COUNT = 20;

    private function addShared(string $item, string $engine, string $profile): void
    {
        $owner = $this->scenario->first;
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $this->app->players->access->current($owner));
        $this->app->commands->execute($owner, new CommandEnvelope(new OperationId('add-'.$item), 'mixed',
            CommandKind::AddItem, roomRevision: $room->revision, arguments: [
                'itemId' => $item,
                'instanceId' => self::INSTANCE,
                'spec' => (new ItemSpec($engine, $profile, []))->toArray(),
            ]));
    }

    public function testDifferentDemoEnginesCanShareAnInstanceIdWithoutSharingState(): void
    {
        $this->table();
        $this->addShared('a-slot', 'slot', 'classic');
        $this->addShared('b-wheel', 'roulette', 'european');
        $s = $this->scenario;
        $views = $this->app->lobby->views;
        $public = AccessContext::spectator();
        $slotId = new ItemId('a-slot');
        $wheelId = new ItemId('b-wheel');
        $wheel = $views->item($wheelId, $public)->toArray();
        $s->act('a-slot', $s->first, 'spin', ['stake' => 2]);
        self::assertSame($wheel, $views->item($wheelId, $public)->toArray());
        $s->act('b-wheel', $s->second, 'bet', ['stake' => 20, 'pocket' => 8]);
        $page = $views->search($public, limit: 2);
        self::assertSame(['a-slot', 'b-wheel'], array_map(static fn (PlacementView $v): string => $v->id->value, $page));
        foreach ($page as $listing) {
            self::assertSame(self::INSTANCE, $listing->engine->id->value);
            self::assertTrue($listing->engine->busy);
            self::assertSame($views->item($listing->id, $public)->toArray(), $listing->toArray());
        }
        self::assertArrayNotHasKey('pockets', $page[0]->engine->data);
        self::assertSame(37, $page[1]->engine->data['pockets']);
        $s->act('a-slot', $s->first, 'collect');
        self::assertSame($page[1]->toArray(), $views->item($wheelId, $public)->toArray());
        $settled = $views->item($slotId, $public);
        self::assertTrue($settled->accepting);
        self::assertSame(1, $settled->engine->data['rounds']);
        $s->act('b-wheel', $s->second, 'resolve');
        self::assertSame($settled->toArray(), $views->item($slotId, $public)->toArray());
        self::assertSame(1, $views->item($wheelId, $public)->engine->data['rounds']);
    }

    public function testSharedIdsSurviveConcurrentCommandsRestartAndIndependentRemoval(): void
    {
        $this->table();
        $this->addShared('a-slot', 'slot', 'classic');
        $this->addShared('b-wheel', 'roulette', 'european');
        $s = $this->scenario;
        $public = AccessContext::spectator();
        $card = $this->app->lobby->views->item(new ItemId('holdem-one'), $public);
        self::assertSame(self::INSTANCE, $card->engine->id->value);
        $spin = $s->envelope('a-slot', $s->first, 'spin', ['stake' => 2]);
        $bet = $s->envelope('b-wheel', $s->second, 'bet', ['stake' => 10, 'pocket' => 2]);
        $this->successes((new RaceRunner())->run($this->command($spin, $s->first), $this->command($bet, $s->second)), 2);
        $restarted = new Application((new Connection())->open(), $this->app->clock);
        $views = $restarted->lobby->views;
        $busy = new ItemFilter(available: false);
        [$slot, $wheel] = $views->search($public, $busy);
        self::assertSame('a-slot', $slot->id->value);
        self::assertSame('b-wheel', $wheel->id->value);
        self::assertTrue($slot->engine->busy);
        self::assertTrue($wheel->engine->busy);
        self::assertSame($card->id->value, $views->search($public, new ItemFilter(available: true))[0]->id->value);
        $owner = $restarted->players->access->current($s->first);
        $room = $views->room($slot->roomId, $owner);
        $remove = new CommandEnvelope(new OperationId('remove-slot'), $slot->id->value,
            CommandKind::RemoveItem, roomRevision: $room->revision, itemRevision: $slot->revision);
        $restarted->commands->execute($s->first, $remove);
        $s->act('a-slot', $s->first, 'collect');
        self::assertSame([], $views->search($public, new ItemFilter(engine: 'slot')));
        self::assertSame($wheel->toArray(), $views->search($public, $busy)[0]->toArray());
        self::assertSame($card->toArray(), $views->item($card->id, $public)->toArray());
        $s->act('b-wheel', $s->second, 'resolve');
        self::assertSame([], $views->search($public, $busy));
        $this->reject(function (): void {
            $this->addShared('other-wheel', 'roulette', 'european');
        });
        self::assertSame(2, $this->countRows('demo_engines'));
    }

    public function testIndependentEngineLocksAndPausedRoomVisibility(): void
    {
        $this->table();
        $this->addShared('a-slot', 'slot', 'classic');
        $this->addShared('b-wheel', 'roulette', 'european');
        $other = new Application((new Connection())->open(), $this->app->clock);
        $views = $this->app->lobby->views;
        $public = AccessContext::spectator();
        $this->app->unit->run(function () use ($other, $public, $views): void {
            $views->item(new ItemId('a-slot'), $public);
            $other->unit->run(function () use ($other, $public): void {
                $other->unit->connection()->exec("SET LOCAL lock_timeout = '300ms'");
                self::assertSame(37, $other->lobby->views->item(new ItemId('b-wheel'), $public)->engine->data['pockets']);
            });
        });
        $owner = $this->app->players->access->current($this->scenario->first);
        $room = $views->room(new RoomId('mixed'), $owner);
        $room = $this->app->lobby->rooms->pause($room->id, $room->revision, $owner);
        self::assertSame([], $views->search($public, new ItemFilter(available: true)));
        self::assertCount(3, $views->search($public, new ItemFilter(available: false)));
        $this->app->lobby->rooms->open($room->id, $room->revision, $owner);
        self::assertCount(3, $views->search($public, new ItemFilter(available: true)));
        self::assertSame([], $views->search($public, new ItemFilter(available: false)));
    }

    private function populateSlots(): ItemId
    {
        $s = $this->scenario;
        $s->seed();
        $owner = $this->app->players->access->current($s->first);
        $data = $this->app->lobby->views->room(new RoomId('mixed'), $owner)->policy->toArray();
        $data['id'] = 'sparse';
        $data['quota']['max'] = self::IDLE_COUNT + 2;
        $data['engines']['slot']['quota']['max'] = self::IDLE_COUNT + 1;
        $this->app->lobby->rooms->create(new RoomId('sparse'), new LobbyId('demo-lobby'), 'Sparse slots',
            RoomPolicy::fromArray($data), $owner);
        $s->add('card', roomId: 'sparse');
        for ($n = 1; $n <= self::IDLE_COUNT; ++$n) {
            $s->add(sprintf('a-slot-%02d', $n), 'slot', 'classic', [], 'sparse');
        }
        $s->add('z-busy', 'slot', 'classic', [], 'sparse');
        $s->open('sparse');
        $s->act('z-busy', $s->second, 'spin', ['stake' => 2]);

        return new ItemId(sprintf('a-slot-%02d', self::IDLE_COUNT));
    }

    private function readUnavailable(?ItemId $after): array
    {
        $pdo = $this->app->unit->connection();
        $counter = new MixedListingCounter();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MixedListingStatement::class, [$counter]]);
        try {
            $filter = new ItemFilter(engine: 'slot', available: false);
            $page = $this->app->lobby->views->search(AccessContext::spectator(), $filter, $after, 1);

            return [array_map(static fn (PlacementView $v): string => $v->id->value, $page), $counter->queries];
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
    }

    public function testUnavailableSlotSearchFiltersBeforeThePageLimit(): void
    {
        $lastIdle = $this->populateSlots();
        [$direct, $directCount] = $this->readUnavailable($lastIdle);
        [$sparse, $sparseCount] = $this->readUnavailable(null);
        self::assertSame(['z-busy'], $direct);
        self::assertSame($direct, $sparse);
        self::assertGreaterThan(0, $directCount);
        self::assertSame([], $this->readUnavailable(new ItemId('z-busy'))[0]);
        $this->scenario->act('z-busy', $this->scenario->second, 'collect');
        self::assertSame([], $this->readUnavailable(null)[0]);
        self::assertLessThanOrEqual($directCount, $sparseCount, 'Leading idle slots should not add read batches.');
    }
}
