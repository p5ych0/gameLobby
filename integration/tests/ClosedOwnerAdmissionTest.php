<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;

final class ClosedOwnerAdmissionTest extends IntegrationTestCase
{
    // This fixture has no successor and only its owner can start a match.
    public function testClosingTheOnlyStarterCannotLeaveAnOpenTableThatStillTakesHolds(): void
    {
        $this->table(0);
        $s = $this->scenario;
        $guest = new PlayerContext(new PlayerId('1003'), 'device-three');
        $s->player($guest, 'Claire', 1500);
        $access = $this->app->players->access->current($guest);
        $filter = new ItemFilter(room: new RoomId('mixed'), engine: 'cards', available: true);
        self::assertCount(1, $this->app->lobby->views->search($access, $filter));
        $profiles = $this->app->players->profiles;
        try {
            $profiles->changeStatus($s->first->player, ProfileStatus::Closed);
        } catch (DomainException) {
            // Refusing closure until the owner removes or transfers the table is also valid.
            self::assertSame(ProfileStatus::Active, $profiles->get($s->first->player)->status);
            self::assertCount(1, $this->app->lobby->views->search($access, $filter));

            return;
        }

        self::assertSame(ProfileStatus::Closed, $profiles->get($s->first->player)->status);
        $before = $this->app->players->store->scan(RecordKind::Journal);
        $this->reject(fn (): array => $s->act('holdem-one', $guest, 'join', ['seat' => 2]), DomainException::class);
        self::assertSame($before, $this->app->players->store->scan(RecordKind::Journal));
        self::assertSame(3000, $s->balance($guest)->available->units);
        self::assertSame(0, $s->balance($guest)->reservedForPlay->units);
        self::assertSame([], $this->app->lobby->views->search($access, $filter));
    }
}
