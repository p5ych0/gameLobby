<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;

final class CatalogueTest extends IntegrationTestCase
{
    public function testMixedCatalogueEnforcesEachQuotaAndRestoresDifferentEngineTypes(): void
    {
        $s = $this->scenario;
        $s->seed();
        $s->add('one');
        $s->add('two');
        $this->reject(fn (): mixed => $s->add('third-card'), DomainException::class);
        $s->add('slot', 'slot', 'classic', []);
        $this->reject(fn (): mixed => $s->add('second-slot', 'slot', 'classic', []), DomainException::class);
        $s->add('wheel', 'roulette', 'european', []);
        $this->reject(fn (): mixed => $s->add('second-wheel', 'roulette', 'european', []), DomainException::class);
        $s->open();
        $s->act('slot', $s->first, 'spin', ['stake' => 2]);
        $s->act('wheel', $s->second, 'bet', ['stake' => 20, 'pocket' => 8]);
        $s->act('slot', $s->first, 'collect');
        $s->act('wheel', $s->second, 'resolve');
        self::assertSame(1, $this->app->lobby->views->item(new ItemId('slot'), AccessContext::spectator())->engine->data['rounds']);
        self::assertSame(1, $this->app->lobby->views->item(new ItemId('wheel'), AccessContext::spectator())->engine->data['rounds']);
        self::assertCount(4, $this->app->lobby->views->search(AccessContext::spectator()));
    }

    public function testOnePlayerCannotStartAndASeventhCannotJoinASixSeatTable(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'join', ['seat' => 1]);
        $s->act('holdem-one', $s->first, 'ready');
        $this->reject(fn (): mixed => $s->act('holdem-one', $s->first, 'start'), DomainException::class);
        $s->act('holdem-one', $s->second, 'join', ['seat' => 2]);
        for ($number = 3; $number <= 7; ++$number) {
            $actor = new PlayerContext(new PlayerId('100'.$number), 'device-'.$number);
            $s->player($actor, 'Player '.$number, 1500);
            if ($number < 7) {
                $s->act('holdem-one', $actor, 'join', ['seat' => $number]);
            } else {
                $this->reject(fn (): mixed => $s->act('holdem-one', $actor, 'join', ['seat' => 7]), DomainException::class);
                self::assertSame(3000, $s->balance($actor)->available->units);
            }
        }
        $public = $this->app->lobby->views->item(new ItemId('holdem-one'), AccessContext::spectator());
        self::assertSame(6, $public->engine->data['occupied']);
        self::assertSame(0, $public->engine->freeSeats);
        self::assertSame(6, count($this->app->cards->runtime->store->find('table-holdem-one')->seats()));
    }
}
