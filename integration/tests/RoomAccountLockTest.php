<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use PDO;
use PDOStatement;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Tests\Support\AdvisoryBarrierStatement;
use P5ych0\GameIntegration\Tests\Support\RaceChild;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use Throwable;

final class RoomAccountLockTest extends RaceTestCase
{
    public function testRoomClosureAndTopUpCannotInvertUnreservedSeatAccountAndProfileLocks(): void
    {
        $this->prepareUnreservedSeat();
        $s = $this->scenario;
        $request = new TransferRequest(new OperationId('room-close-credit'), $s->second->player,
            new Amount(new AssetId('CHIP'), 2), $this->app->players->provider->id());
        $child = new RaceChild(['kind' => 'top-up', 'request' => $request->toArray()]);
        $pdo = $this->app->unit->connection();
        try {
            $ready = $child->read();
            self::assertTrue($ready['ready']);
            self::assertNotSame(getmypid(), $ready['process']);
            self::assertNotSame((int) $pdo->query('SELECT pg_backend_pid()')->fetchColumn(), $ready['connection']);
            $this->armBarrier($pdo, $child, $ready['connection']);
            $results = [$this->closeRoom(), $child->read()];
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
            $child->close();
        }
        $this->successes($results, 2);
        self::assertSame([], $this->app->cards->runtime->store->find('table-holdem-one')->seats());
        $this->app->players->worker->dispatch($request->id);
        self::assertSame(3002, $s->balance($s->second)->available->units);
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    private function prepareUnreservedSeat(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->act('holdem-one', $s->second, 'join', ['seat' => 2]);
        $actor = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $actor);
        $item = $this->app->lobby->views->item(new ItemId('holdem-one'), $actor);
        $spec = new ItemSpec('cards', 'holdem', ['buyInChips' => 800, 'hands' => 1]);
        $this->app->commands->execute($s->first, new CommandEnvelope(new OperationId('release-old-hold'), 'holdem-one',
            CommandKind::ConfigureItem, roomRevision: $room->revision, itemRevision: $item->revision,
            arguments: ['spec' => $spec->toArray()]));
        self::assertNull($this->app->cards->runtime->store->find('table-holdem-one')->seats()[0]->reservation);
    }

    private function armBarrier(PDO $pdo, RaceChild $child, int $pid): void
    {
        $released = false;
        $key = json_encode(['player-profile', $this->scenario->second->player->value], JSON_THROW_ON_ERROR);
        $barrier = function (string $locked) use (&$released, $key, $pdo, $child, $pid): void {
            if ($released || $locked !== $key) {
                return;
            }
            $released = true;
            $child->release();
            $this->waitForBlocked($pdo, $pid);
        };
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AdvisoryBarrierStatement::class, [$barrier]]);
    }

    private function waitForBlocked(PDO $pdo, int $pid): void
    {
        $deadline = microtime(true) + 5;
        do {
            $row = $pdo->query('SELECT pg_backend_pid() = ANY(pg_blocking_pids('.$pid.'))')->fetchColumn();
            if ($row === true) {
                return;
            }
            usleep(1000);
        } while (microtime(true) < $deadline);
        self::fail('The independent top-up did not reach the parent-held account/profile lock.');
    }

    private function closeRoom(): array
    {
        try {
            $s = $this->scenario;
            $actor = $this->app->players->access->current($s->first);
            $room = $this->app->lobby->views->room(new RoomId('mixed'), $actor);
            $this->app->commands->execute($s->first, new CommandEnvelope(new OperationId('close-unreserved'), 'mixed',
                CommandKind::CloseRoom, roomRevision: $room->revision));

            return ['ok' => true];
        } catch (Throwable $error) {
            return ['ok' => false, 'type' => $error::class, 'code' => $error->getCode()];
        }
    }
}
