<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use JsonException;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Storage\Sql;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\Unit;

final class ListingTest extends IntegrationTestCase
{
    public function testCardFiltersRunBeforeThePageLimit(): void
    {
        $s = $this->scenario;
        $s->seed();
        $s->add('A');
        $s->add('B');
        $store = new PgCatalogStore($this->app->unit);
        self::assertSame([], $store->items(new ItemFilter(engine: 'cards', available: true), null, 1));
        $s->open();
        $s->start('A');
        $available = new ItemFilter(engine: 'cards', available: true);
        self::assertSame(['B'], array_keys($store->items($available, null, 1)));
        self::assertSame(['B'], array_keys($store->items(new ItemFilter(freeSeats: 5), null, 1)));
        self::assertSame(['A'], array_keys($store->items(new ItemFilter(available: false), null, 2)));
        foreach ([[600, Unit::HalfChips], [601, Unit::WholeChips], [599, Unit::WholeChips]] as [$amount, $unit]) {
            $filter = new ItemFilter(engine: 'cards', entryAmount: $amount, entryUnit: $unit);
            self::assertSame([], $store->items($filter, null, 2));
        }
        $matching = new ItemFilter(entryAmount: 600, entryUnit: Unit::WholeChips);
        self::assertSame(['A', 'B'], array_keys($store->items($matching, null, 2)));
    }

    public function testInvalidOccupancyCannotBecomePublicData(): void
    {
        $this->table();
        $views = $this->app->lobby->views;
        self::assertSame(1, $views->rooms(AccessContext::spectator())[0]->itemCount);
        $this->app->unit->run(function (): void {
            (new Sql($this->app->unit))->execute("UPDATE game_tables SET listing =
                jsonb_set(listing, '{data,occupied}', '[42]'::jsonb)");
        });
        $this->reject(fn (): array => $views->search(AccessContext::spectator()), DomainException::class);
    }

    public function testListingSkipsPrivateCheckpointsAndKeysetPagesAreStable(): void
    {
        $s = $this->scenario;
        $s->seed();
        $s->add('A');
        $s->add('a');
        $s->add('slot', 'slot', 'classic', []);
        $s->open();
        $s->start('A');
        $views = $this->app->lobby->views;
        $actor = $this->app->players->access->current($s->first);
        $filter = new ItemFilter(new RoomId('mixed'), 'cards', 'holdem', entryAmount: 600, entryUnit: Unit::WholeChips);
        $this->app->unit->run(function (): void {
            (new Sql($this->app->unit))->execute("UPDATE game_sessions SET checkpoint = 'invalid-test-fixture'");
        });
        $first = $views->search($actor, $filter, limit: 1);
        self::assertCount(1, $first);
        self::assertSame('A', $first[0]->id->value);
        self::assertSame(['status' => 'running', 'occupied' => 2], $first[0]->engine->data);
        self::assertFalse($first[0]->accepting);
        self::assertSame(4, $first[0]->engine->freeSeats);
        $second = $views->search($actor, $filter, $first[0]->id, 1);
        self::assertSame('a', $second[0]->id->value);
        self::assertTrue($second[0]->accepting);
        self::assertSame([], $views->search($actor, $filter, $second[0]->id, 1));
        self::assertSame('a', $views->search($actor, new ItemFilter(engine: 'cards', available: true), limit: 1)[0]->id->value);
        self::assertCount(1, $views->search(AccessContext::spectator(), new ItemFilter(engine: 'slot')));
        self::assertSame([], $views->search($actor, new ItemFilter(engine: 'cards', entryAmount: 600, entryUnit: Unit::HalfChips)));
        $this->reject(fn (): mixed => $views->item(new ItemId('A'), $actor), JsonException::class);
    }
}
