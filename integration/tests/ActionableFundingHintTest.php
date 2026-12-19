<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use PHPUnit\Framework\Attributes\DataProvider;

final class ActionableFundingHintTest extends IntegrationTestCase
{
    public static function barriers(): array
    {
        return ['paused room' => [true], 'blocked owner' => [false]];
    }

    #[DataProvider('barriers')]
    public function testDoNotSuggestFundingForAnInadmissibleJoin(bool $pause): void
    {
        $this->table(500);
        $s = $this->scenario;
        $guest = $this->app->players->access->current($s->second);
        $owner = $this->app->players->access->current($s->first);
        $views = $this->app->lobby->views;
        $id = new ItemId('holdem-one');
        $before = $views->item($id, $guest);
        self::assertTrue($before->accepting);
        self::assertSame(200, $before->engine->data['funding_requirement']['deficit']);
        if ($pause) {
            $room = $views->room(new RoomId('mixed'), $owner);
            $this->app->lobby->rooms->pause($room->id, $room->revision, $owner);
        } else {
            $this->app->players->profiles->changeStatus($s->first->player, ProfileStatus::Blocked);
        }
        $blocked = $views->item($id, $guest);
        self::assertFalse($blocked->accepting);
        self::assertNotContains('join', $blocked->engine->data['actions']);
        self::assertSame(1000, $s->balance($s->second)->available->units);
        self::assertArrayNotHasKey('funding_requirement', $blocked->engine->data);
    }

    public function testFullTableDoesNotSendAGuestToTopUp(): void
    {
        $this->table(500);
        $s = $this->scenario;
        $id = new ItemId('holdem-one');
        $guest = $this->app->players->access->current($s->second);
        $views = $this->app->lobby->views;
        $before = $views->item($id, $guest)->engine;
        self::assertSame('join', $before->data['funding_requirement']['action']);
        for ($seat = 1; $seat <= $before->freeSeats; ++$seat) {
            $player = new PlayerContext(new PlayerId('guest-' . $seat), 'device-' . $seat);
            $s->player($player, 'Guest ' . $seat, 600);
            $s->act('holdem-one', $player, 'join', ['seat' => $seat]);
        }
        $full = $views->item($id, $guest)->engine;
        self::assertSame(0, $full->freeSeats);
        self::assertFalse($full->accepting);
        self::assertArrayNotHasKey('funding_requirement', $full->data);
    }
}
