<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use DomainException;
use Fiber;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\LobbyApplication;
use P5ych0\GameLobby\Engine\EngineRegistry;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Storage\MemoryStore;
use P5ych0\GameLobby\Storage\RecordKind;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;
use P5ych0\GameLobby\Tests\Support\LobbyTestCase;

final class IsolationTest extends LobbyTestCase
{
    public function testIndependentRoomsAndFreshServiceInstancesRetainOnlyTheirOwnState(): void
    {
        $s = new LobbyScenario();
        $s->room('friends', $s->policy('friends'));
        $s->add('table');
        $s->add('friends-table', profile: 'preferans-sochi', room: 'friends');
        $s->open();
        $s->act('table', 'join', $s->owner);
        $restored = new LobbyApplication($s->store, new EngineRegistry($s->cards, $s->slot, $s->roulette), $s->rules, $s->clock);
        $before = [$s->store->capture(), $s->records->capture()];
        self::assertSame(1, $restored->views->item(new ItemId('table'), $s->owner)->engine->data['participants']);
        $friends = $restored->views->item(new ItemId('friends-table'), $s->owner);
        self::assertSame(0, $friends->engine->data['participants']);
        self::assertSame('score_only', $friends->spec->fields['mode']);
        self::assertArrayNotHasKey('asset', $friends->spec->fields);
        self::assertSame([3], $friends->spec->fields['players']);
        $restored->views->search(AccessContext::spectator());
        self::assertSame($before, [$s->store->capture(), $s->records->capture()]);
        $this->reject(fn (): mixed => $s->add('friends-other', profile: 'preferans-sochi', room: 'friends'), 'room_quota');
    }

    public function testSeparateEngineTransactionsCannotPretendToBeAtomic(): void
    {
        $s = new LobbyScenario();
        $foreign = new MemoryStore();
        $app = new LobbyApplication($foreign, $s->registry, $s->rules, $s->clock);
        $foreign->transaction()->run(function () use ($s, $foreign): void {
            foreach ($s->store->scan(RecordKind::Room) as $room) {
                $foreign->insert(RecordKind::Room, $room['id'], $room);
            }
        });
        $this->reject(fn (): mixed => $app->items->add(new RoomId('mixed'), 0, new ItemId('foreign'),
            new InstanceId('foreign-instance'), new ItemSpec('cards', 'holdem', []), $s->owner));
        self::assertSame([], $foreign->scan(RecordKind::Item));
    }

    public function testNestedRollbackRestoresAllEnlistedParticipants(): void
    {
        $s = new LobbyScenario();
        $before = [$s->store->capture(), $s->records->capture()];
        $this->reject(function () use ($s): void {
            $s->store->transaction()->run(function () use ($s): void {
                $s->add('committed-only-inside');
                throw new DomainException('Abort outer operation.');
            });
        });
        self::assertSame($before, [$s->store->capture(), $s->records->capture()]);
    }

    public function testAnotherFiberCannotReadOrMutateAnOpenTransaction(): void
    {
        $s = new LobbyScenario();
        $fiber = new Fiber(function () use ($s): void {
            $s->store->transaction()->run(static function (): void {
                Fiber::suspend();
            });
        });
        $fiber->start();
        $this->reject(fn (): mixed => $s->store->scan(RecordKind::Room));
        $this->reject(fn (): mixed => $s->store->transaction()->run(static fn (): int => 1));
        $fiber->resume();
        self::assertCount(1, $s->store->scan(RecordKind::Room));
        $this->reject(fn (): mixed => $s->store->insert(RecordKind::Room, 'outside', []));
    }
}
