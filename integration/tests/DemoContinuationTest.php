<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Access\RoomInvitation;
use P5ych0\GameLobby\Catalog\RoomView;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use PHPUnit\Framework\Attributes\DataProvider;

final class DemoContinuationTest extends IntegrationTestCase
{
    private function privateRoom(string $engine, string $profile): RoomView
    {
        $this->table();
        $s = $this->scenario;
        $s->add('demo', $engine, $profile, []);
        $owner = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $data = $room->policy->toArray();
        $data['visibility'] = 'private';
        $room = $this->app->lobby->rooms->configure($room->id, $room->revision, $owner, RoomPolicy::fromArray($data));

        return $this->app->lobby->rooms->invite($room->id, $room->revision, $owner, new RoomInvitation('guest', '1002', 2000000010));
    }

    public static function endings(): iterable
    {
        yield 'slot' => ['slot', 'classic', 'spin', ['stake' => 2], 'collect'];
        yield 'roulette' => ['roulette', 'european', 'bet', ['stake' => 20, 'pocket' => 8], 'resolve'];
    }

    #[DataProvider('endings')]
    public function testExistingRoundCanFinishAfterExpiryButCannotStartAnother(string $engine, string $profile,
        string $start, array $arguments, string $finish): void
    {
        $this->privateRoom($engine, $profile);
        $s = $this->scenario;
        $owner = $this->app->players->access->current($s->first);
        $s->act('demo', $s->second, $start, $arguments);
        $later = new Application($this->app->unit->connection(), new Clock(2000000010));
        $next = new Scenario($later);
        $guest = $later->players->access->current($next->second);
        self::assertSame([], $later->lobby->views->search($guest));
        $result = $next->act('demo', $next->second, $finish);
        self::assertFalse($result['accepting']);
        self::assertSame(1, $result['engine']['data']['rounds']);
        self::assertFalse($later->lobby->views->item(new ItemId('demo'), $owner)->engine->busy);
        $this->reject(fn (): array => $next->act('demo', $next->second, $start, $arguments), DomainException::class);
    }

    #[DataProvider('endings')]
    public function testForcedRevocationRequiresNewPermissionToCompleteTheRound(string $engine, string $profile,
        string $start, array $arguments, string $finish): void
    {
        $room = $this->privateRoom($engine, $profile);
        $s = $this->scenario;
        $owner = $this->app->players->access->current($s->first);
        $s->act('demo', $s->second, $start, $arguments);
        $room = $this->app->lobby->rooms->revoke($room->id, $room->revision, $owner, 'guest');
        $this->reject(fn (): array => $s->act('demo', $s->second, $finish), DomainException::class);
        $this->app->lobby->rooms->invite($room->id, $room->revision, $owner, new RoomInvitation('new', '1002', 2000000010));
        self::assertSame(1, $s->act('demo', $s->second, $finish)['engine']['data']['rounds']);
    }
}
