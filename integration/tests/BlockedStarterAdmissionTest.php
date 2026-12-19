<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;

final class BlockedStarterAdmissionTest extends IntegrationTestCase
{
    // Proposed host policy. This table can be started only by its sole owner.
    public function testWaitingTableSuspendsNewHoldsUntilItsStarterReturns(): void
    {
        $this->table();
        $s = $this->scenario;
        $guest = $this->app->players->access->current($s->second);
        $filter = new ItemFilter(engine: 'cards', available: true);
        $profiles = $this->app->players->profiles;
        $views = $this->app->lobby->views;
        self::assertCount(1, $views->search($guest, $filter));
        $profiles->changeStatus($s->first->player, ProfileStatus::Blocked);
        $before = $this->app->players->store->scan(RecordKind::Journal);
        $this->reject(fn (): array => $s->act('holdem-one', $s->second, 'join', ['seat' => 2]), DomainException::class);
        self::assertSame($before, $this->app->players->store->scan(RecordKind::Journal));
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
        self::assertSame([], $views->search($guest, $filter));

        $profiles->changeStatus($s->first->player, ProfileStatus::Active);
        self::assertCount(1, $views->search($guest, $filter));
        $s->act('holdem-one', $s->second, 'join', ['seat' => 2], 'after-resume');
        self::assertSame(1200, $s->balance($s->second)->reservedForPlay->units);
    }
    public function testReactivatingOwnerDoesNotReopenAnAdministrativelyPausedRoom(): void
    {
        $this->table();
        $s = $this->scenario;
        $owner = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $this->app->lobby->rooms->pause($room->id, $room->revision, $owner);
        $profiles = $this->app->players->profiles;
        $profiles->changeStatus($s->first->player, ProfileStatus::Blocked);
        $profiles->changeStatus($s->first->player, ProfileStatus::Active);
        $guest = $this->app->players->access->current($s->second);
        self::assertSame([], $this->app->lobby->views->search($guest, new ItemFilter(engine: 'cards', available: true)));
        $this->reject(fn (): array => $s->act('holdem-one', $s->second, 'join', ['seat' => 2]), DomainException::class);
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
    }

}
