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
use P5ych0\GamePlayer\Profile\ProfileStatus;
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
    public function testBlockedRoundIsPrivateAndRecoverableBeforeClosure(string $engine, string $profile,
        string $start, array $arguments, string $finish): void
    {
        $this->table();
        $s = $this->scenario;
        $s->add('demo', $engine, $profile, []);
        $s->act('demo', $s->second, $start, $arguments);
        $id = new ItemId('demo');
        $profiles = $this->app->players->profiles;
        $profiles->changeStatus($s->second->player, ProfileStatus::Blocked);
        $guest = $this->app->players->access->current($s->second);
        $blocked = $this->app->lobby->views->item($id, $guest)->engine;
        self::assertTrue($blocked->busy);
        self::assertNull($blocked->data['ownParticipation']);
        self::assertNull($blocked->data['session_id']);
        self::assertSame([], $this->app->lobby->commands->actions($id, $guest)->actions);
        $this->reject(fn (): array => $s->act('demo', $s->second, $finish), DomainException::class);
        $this->reject(fn (): mixed => $profiles->changeStatus($s->second->player, ProfileStatus::Closed), DomainException::class);
        $profiles->changeStatus($s->second->player, ProfileStatus::Active);
        self::assertSame(1, $s->act('demo', $s->second, $finish)['engine']['data']['rounds']);
        $this->reject(fn (): mixed => $profiles->changeStatus($s->second->player, ProfileStatus::Closed), DomainException::class);
        $this->app->players->worker->dispatch($s->withdraw($s->second, 1500, 'withdraw-round')->id);
        self::assertSame(0, $s->balance($s->second)->available->units);
        $profiles->changeStatus($s->second->player, ProfileStatus::Closed);
        $this->reject(fn (): array => $s->act('demo', $s->second, $start, $arguments), DomainException::class);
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
