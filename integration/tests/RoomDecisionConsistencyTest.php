<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use PDO;
use PDOStatement;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\PlayerReadBarrierStatement;
use P5ych0\GameLobby\Catalog\PlacementView;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Storage\RecordKind;
use PHPUnit\Framework\Attributes\DataProvider;

final class RoomDecisionConsistencyTest extends IntegrationTestCase
{
    public static function changes(): array
    {
        return [
            'pause for funded guest' => [false, 1500],
            'reopen for funded guest' => [true, 1500],
            'reopen for underfunded guest' => [true, 500],
        ];
    }

    #[DataProvider('changes')]
    public function testEmptyPublicTableUsesOneRoomDecision(bool $reopen, int $chips): void
    {
        $this->table($chips);
        $s = $this->scenario;
        $guest = $this->app->players->access->current($s->second);
        $other = new Application((new Connection())->open(), $this->app->clock);
        $owner = $other->players->access->current($s->first);
        $room = $other->lobby->views->room(new RoomId('mixed'), $owner);
        if ($reopen) {
            $room = $other->lobby->rooms->pause($room->id, $room->revision, $owner);
        }
        $fired = false;
        $change = static function () use (&$fired, $other, $room, $owner, $reopen): void {
            if (!$fired) {
                $fired = true;
                if ($reopen) {
                    $other->lobby->rooms->open($room->id, $room->revision, $owner);
                } else {
                    $other->lobby->rooms->pause($room->id, $room->revision, $owner);
                }
            }
        };
        $pdo = $this->app->unit->connection();
        $params = [RecordKind::Profile, $s->second->player->value, $change];
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PlayerReadBarrierStatement::class, $params]);
        try {
            $during = $this->app->lobby->views->item(new ItemId('holdem-one'), $guest);
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertTrue($fired, 'The barrier must run during the read.');
        $next = $this->app->lobby->views->item($during->id, $guest);
        self::assertSame($reopen, $next->accepting);
        $this->assertConsistent($next, $chips);
        $this->assertConsistent($during, $chips);
    }

    private function assertConsistent(PlacementView $placement, int $chips): void
    {
        // All other admission conditions are fixed for this guest at this empty table.
        $data = $placement->engine->data;
        self::assertSame($placement->accepting && $chips >= 600, in_array('join', $data['actions'], true));
        self::assertSame($placement->accepting && $chips < 600, isset($data['funding_requirement']));
    }
}
