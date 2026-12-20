<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use PDO;
use PDOStatement;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\CommandData;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\PlacementReadBarrierStatement;
use P5ych0\GameIntegration\Tests\Support\RaceChild;
use P5ych0\GameLobby\Catalog\PlacementView;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;

final class TablePersistenceTest extends IntegrationTestCase
{
    public function testNestedReadCannotMixARunningTableWithATerminalSession(): void
    {
        $this->table();
        $this->scenario->start();
        $guest = $this->app->players->access->current($this->scenario->second);
        $read = fn (): PlacementView => $this->app->lobby->views->item(new ItemId('holdem-one'), $guest);
        $before = $read();
        $other = new Scenario(new Application((new Connection())->open(), $this->app->clock));
        $fired = false;
        $fold = static function () use ($other, &$fired): void {
            if (!$fired) {
                $fired = true;
                $other->act('holdem-one', $other->first, 'act', ['action' => 'fold', 'arguments' => []]);
            }
        };
        $pdo = $this->app->unit->connection();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PlacementReadBarrierStatement::class, [$fold, true]]);
        try {
            $during = $this->app->unit->run($read);
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertTrue($fired);
        $after = $read();
        self::assertSame('running', $before->engine->data['status']);
        self::assertSame('settling', $after->engine->data['status']);
        $digest = static fn (PlacementView $item): string => hash('sha256', json_encode($item->toArray(), JSON_THROW_ON_ERROR));
        self::assertContains($digest($during), [$digest($before), $digest($after)]);
        self::assertFalse($pdo->inTransaction());
    }

    public function testNestedReadReportsCorruptSessionMetadata(): void
    {
        $this->table();
        $this->scenario->start();
        $guest = $this->app->players->access->current($this->scenario->second);
        $this->app->unit->connection()->exec('UPDATE game_sessions SET revision = revision + 1');
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Session metadata differs from its exact checkpoint.');
        $this->app->unit->run(fn (): PlacementView => $this->app->lobby->views->item(new ItemId('holdem-one'), $guest));
    }

    public function testExactTextCheckpointContinuesInANewProcessWithoutConsumingRandomnessOnRestore(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->start();
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        $snapshot = $table->toArray()['match']['session'];
        $row = $this->app->unit->connection()->query('SELECT checkpoint, pg_typeof(checkpoint)::text AS type FROM game_sessions')->fetch();
        self::assertSame('text', $row['type']);
        self::assertSame(hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR)), hash('sha256', $row['checkpoint']));
        $command = $s->envelope('holdem-one', $s->first, 'act', ['action' => 'fold', 'arguments' => []], 'fresh-process-fold');
        $child = new RaceChild(['kind' => 'command', 'command' => (new CommandData())->encode($command)]);
        try {
            $ready = $child->read();
            self::assertTrue($ready['ready']);
            self::assertNotSame(getmypid(), $ready['process']);
            $child->release();
            self::assertTrue($child->read()['ok']);
        } finally {
            $child->close();
        }
        $after = $this->app->cards->runtime->store->find($table->id);
        self::assertSame('settling', $after->status()->value);
        self::assertSame(hash('sha256', json_encode($snapshot['random'], JSON_THROW_ON_ERROR)),
            hash('sha256', json_encode($after->toArray()['match']['session']['random'], JSON_THROW_ON_ERROR)));
    }

    public function testTwoTablesWithTheSameLocalPlayersKeepDifferentSessionsAndRandomStreams(): void
    {
        $s = $this->scenario;
        $s->seed();
        $s->add('one');
        $s->add('two');
        $s->open();
        $s->start('one');
        $s->start('two');
        $one = $this->app->cards->runtime->store->find('table-one')->toArray()['match'];
        $two = $this->app->cards->runtime->store->find('table-two')->toArray()['match'];
        self::assertNotSame($one['context']['session_id'], $two['context']['session_id']);
        self::assertNotSame(hash('sha256', json_encode($one['session']['random'], JSON_THROW_ON_ERROR)),
            hash('sha256', json_encode($two['session']['random'], JSON_THROW_ON_ERROR)));
        $before = hash('sha256', json_encode($two, JSON_THROW_ON_ERROR));
        $s->act('one', $s->first, 'act', ['action' => 'fold', 'arguments' => []]);
        self::assertSame($before, hash('sha256', json_encode($this->app->cards->runtime->store->find('table-two')->toArray()['match'], JSON_THROW_ON_ERROR)));
    }

    public function testOldSessionCannotActInANewMatchEvenWithRevisionZero(): void
    {
        $this->table();
        $s = $this->scenario;
        $start = $s->start();
        $oldSession = $start['engine']['data']['session_id'];
        $terminal = $s->act('holdem-one', $s->first, 'act', ['action' => 'fold', 'arguments' => []]);
        $this->app->settlements->run($terminal['engine']['data']['match_id']);
        $third = new PlayerContext(new PlayerId('1003'), 'third-device');
        $s->player($third, 'Claire', 1500);
        $s->act('holdem-one', $s->first, 'join', ['seat' => 2]);
        $s->act('holdem-one', $third, 'join', ['seat' => 6]);
        $s->act('holdem-one', $s->first, 'ready');
        $s->act('holdem-one', $third, 'ready');
        $new = $s->act('holdem-one', $s->first, 'start');
        self::assertSame(0, $new['engine']['data']['session_revision']);
        self::assertNotSame($oldSession, $new['engine']['data']['session_id']);
        self::assertSame('1003', $new['engine']['data']['mapping']['p2']['player_id']);
        $stale = new CommandEnvelope(new OperationId('old-session-new-revisions'), 'holdem-one', CommandKind::Engine,
            itemRevision: $new['revision'], engineRevision: $new['engine']['revision'], sessionId: $oldSession,
            arguments: ['instanceId' => 'table-holdem-one', 'action' => 'act', 'arguments' => ['action' => 'fold', 'session_revision' => 0, 'arguments' => []]]);
        $before = (new DatabaseDigest($this->app->unit->connection()))->all();
        $this->reject(fn (): mixed => $this->app->commands->execute($s->first, $stale), DomainException::class);
        self::assertSame($before, (new DatabaseDigest($this->app->unit->connection()))->all());
    }
}
