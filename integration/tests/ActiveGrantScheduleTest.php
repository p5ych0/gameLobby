<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Storage\WorkSchedule;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Access\RoomInvitation;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Storage\CatalogRepository;

final class ActiveGrantScheduleTest extends IntegrationTestCase
{
    public function testNormalMoveDoesNotRescheduleAnExpiredInvitationDuringAnActiveMatch(): void
    {
        $db = $this->app->unit->connection();
        $now = (int) $db->query('SELECT work_time()')->fetchColumn();
        $this->app = new Application($db, new Clock($now - 10));
        $this->scenario = new Scenario($this->app);
        $this->table();
        $owner = $this->app->players->access->current($this->scenario->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $policy = $room->policy->toArray();
        $policy['visibility'] = 'private';
        $room = $this->app->lobby->rooms->configure($room->id, $room->revision, $owner, RoomPolicy::fromArray($policy));
        $this->app->lobby->rooms->invite($room->id, $room->revision, $owner, new RoomInvitation('guest', '1002', $now - 1));
        $started = $this->scenario->start();

        $app = new Application($db, new Clock($now));
        $queue = new WorkSchedule($app->unit);
        $maintenance = new TableMaintenance($app->cards->runtime, new CatalogRepository(new PgCatalogStore($app->unit)));
        // Drain any wake-up carried over from the waiting table before testing the next move.
        foreach ($queue->claim('maintenance') as $job) {
            $maintenance->expire(new ItemId($queue->item($job['subject'])));
            $queue->checked($job, $now);
        }
        self::assertSame([], $queue->claim('maintenance'));

        $s = new Scenario($app);
        $move = $s->act('holdem-one', $s->first, 'act', ['action' => 'call', 'arguments' => []]);
        self::assertSame('running', $move['engine']['data']['status']);
        self::assertSame($started['engine']['data']['match_id'], $move['engine']['data']['match_id']);
        self::assertSame([], $queue->claim('maintenance'), 'A move must not revive an expired room grant deadline.');
        foreach ([$s->second, $s->second, $s->first] as $actor) {
            $s->act('holdem-one', $actor, 'act', ['action' => 'check', 'arguments' => []]);
            self::assertSame([], $queue->claim('maintenance'));
        }
    }

    public function testPausedMatchDoesNotPollInvitationExpiry(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->start();
        $s->act('holdem-one', $s->first, 'act', ['action' => 'call', 'arguments' => []]);
        $s->act('holdem-one', $s->second, 'disconnect');
        $db = $this->app->unit->connection();
        $app = new Application($db, new Clock($this->app->clock->now() + 121));
        $maintenance = new TableMaintenance($app->cards->runtime, new CatalogRepository(new PgCatalogStore($app->unit)));
        $maintenance->expire(new ItemId('holdem-one'));
        self::assertSame('paused', $app->cards->runtime->store->find('table-holdem-one')->status()->value);
        $db->exec("INSERT INTO room_grants(room_id,recipient,expires_at) VALUES ('mixed','1002',work_time()-1)");
        self::assertGreaterThan(time(), $db->query("SELECT maintenance_time('table-holdem-one',NULL,NULL)")->fetchColumn());
    }
}
