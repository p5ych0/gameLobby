<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;

final class AdmissionRaceTest extends RaceTestCase
{
    public function testTwoConnectionsCannotClaimTheLastRoomQuota(): void
    {
        $s = $this->scenario;
        $s->seed();
        $s->add('one');
        $s->add('two');
        $s->add('slot', 'slot', 'classic', []);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $this->app->players->access->current($s->first));
        $commands = [];
        foreach (['wheel-a', 'wheel-b'] as $id) {
            $commands[] = new CommandEnvelope(new OperationId('add-'.$id), 'mixed', CommandKind::AddItem, roomRevision: $room->revision,
                arguments: ['itemId' => $id, 'instanceId' => 'instance-'.$id, 'spec' => (new ItemSpec('roulette', 'european', []))->toArray()]);
        }
        $results = (new RaceRunner())->run($this->command($commands[0], $s->first), $this->command($commands[1], $s->first));
        $this->successes($results, 1);
        self::assertSame(4, $this->app->lobby->views->room($room->id, $this->app->players->access->current($s->first))->itemCount);
        self::assertSame(2, $this->countRows('demo_engines'));
        self::assertSame(2, $this->countRows('game_tables'));
    }

    public function testTwoConnectionsCannotClaimTheLastPhysicalSeat(): void
    {
        $s = $this->scenario;
        $s->seed();
        $third = new PlayerContext(new PlayerId('1003'), 'device-three');
        $s->player($third, 'Claire', 1500);
        $s->add(fields: ['players' => [2], 'buyInChips' => 600, 'hands' => 1]);
        $s->open();
        $s->act('holdem-one', $s->first, 'join', ['seat' => 1]);
        $left = $s->envelope('holdem-one', $s->second, 'join', ['seat' => 2], 'last-seat-two');
        $right = $s->envelope('holdem-one', $third, 'join', ['seat' => 2], 'last-seat-three');
        $this->successes((new RaceRunner())->run($this->command($left, $s->second), $this->command($right, $third)), 1);
        self::assertSame(2, $this->countRows('table_seats'));
        $holds = [$s->balance($s->second)->reservedForPlay->units, $s->balance($third)->reservedForPlay->units];
        sort($holds);
        self::assertSame([0, 1200], $holds);
    }
}
