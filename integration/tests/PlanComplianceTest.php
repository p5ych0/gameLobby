<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\CardGames\Table\MemoryTransaction as CardTransaction;
use P5ych0\GameLobby\Storage\MemoryTransaction as LobbyTransaction;
use P5ych0\GamePlayer\Storage\MemoryStore;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use Swoole\Coroutine;

use function Swoole\Coroutine\run;

final class PlanComplianceTest extends IntegrationTestCase
{
    public function testRevokedGuestCannotBeStartedByTheRoomOwner(): void
    {
        $s = $this->scenario;
        $s->seed();
        $s->room('friends');
        $s->add('preferans', profile: 'preferans-sochi', fields: ['hands' => 1], roomId: 'friends');
        $third = new PlayerContext(new PlayerId('1003'), 'third');
        $s->player($third, 'Claire', 0);
        foreach ([$s->second, $third] as $guest) {
            $this->roomCommand(CommandKind::Invite, ['id' => 'invite-'.$guest->player->value,
                'playerId' => $guest->player->value, 'expiresAt' => 2000001000]);
        }
        $s->open('friends');
        $players = [$s->first, $s->second, $third];
        foreach ($players as $index => $actor) {
            $s->act('preferans', $actor, 'join', ['seat' => $index + 1]);
        }
        foreach ($players as $actor) {
            $s->act('preferans', $actor, 'ready');
        }
        $this->roomCommand(CommandKind::Revoke, ['id' => 'invite-1002']);
        $this->expectException(DomainException::class);
        $s->act('preferans', $s->first, 'start');
    }

    public function testCoreMemoryAdaptersRejectAnotherSwooleCoroutine(): void
    {
        $results = [];
        foreach ([new CardTransaction(), new LobbyTransaction(), new MemoryStore()] as $unit) {
            $rejected = false;
            run(static function () use ($unit, &$rejected): void {
                $unit->run(static function () use ($unit, &$rejected): void {
                    Coroutine::create(static function () use ($unit, &$rejected): void {
                        try {
                            $unit->run(static fn (): bool => true);
                        } catch (DomainException) {
                            $rejected = true;
                        }
                    });
                });
            });
            $results[$unit::class] = $rejected;
        }
        self::assertSame(array_fill_keys(array_keys($results), true), $results);
    }

    private function roomCommand(CommandKind $kind, array $arguments): void
    {
        $s = $this->scenario;
        $view = $this->app->lobby->views->room(new RoomId('friends'), $this->app->players->access->current($s->first));
        $this->app->commands->execute($s->first, new CommandEnvelope(new OperationId('room-'.$view->revision), 'friends',
            $kind, roomRevision: $view->revision, arguments: $arguments));
    }
}
