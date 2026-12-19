<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\MixedListingCounter;
use P5ych0\GameIntegration\Tests\Support\MixedListingStatement;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Catalog\PlacementView;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use PDO;
use PDOStatement;

final class MixedListingQueriesTest extends IntegrationTestCase
{
    private function populate(): void
    {
        $s = $this->scenario;
        $s->seed();
        $owner = $this->app->players->access->current($s->first);
        $data = $this->app->lobby->views->room(new RoomId('mixed'), $owner)->policy->toArray();
        $data['id'] = 'wide';
        $data['quota']['max'] = 21;
        $data['engines']['slot']['quota']['max'] = 20;
        $policy = RoomPolicy::fromArray($data);
        $this->app->lobby->rooms->create(new RoomId('wide'), new LobbyId('demo-lobby'), 'Mixed catalogue', $policy, $owner);
        $s->add('z-table', roomId: 'wide');
        for ($n = 1; $n <= 20; ++$n) {
            $s->add(sprintf('a-slot-%02d', $n), 'slot', 'classic', [], 'wide');
        }
        $s->open('wide');
    }

    private function read(ItemFilter $filter, int $limit): array
    {
        $pdo = $this->app->unit->connection();
        $counter = new MixedListingCounter();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MixedListingStatement::class, [$counter]]);
        try {
            $page = $this->app->lobby->views->search(AccessContext::spectator(), $filter, limit: $limit);
            $ids = array_map(static fn (PlacementView $view): string => $view->id->value, $page);

            return [$ids, $counter->queries];
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
    }

    public function testAFullPageOfSlotSummariesUsesBatchReads(): void
    {
        $this->populate();
        $filter = new ItemFilter(engine: 'slot');
        [$few, $shortCount] = $this->read($filter, 2);
        [$many, $fullCount] = $this->read($filter, 20);
        self::assertSame(['a-slot-01', 'a-slot-02'], $few);
        self::assertCount(20, $many);
        self::assertSame('a-slot-20', $many[19]);
        self::assertGreaterThan(0, $shortCount);
        self::assertLessThanOrEqual($shortCount, $fullCount, 'A single batch must not query each slot separately.');
    }

    public function testFreeSeatSearchCanSkipAnEntirePageOfSlots(): void
    {
        $this->populate();
        [$cards, $cardCount] = $this->read(new ItemFilter(engine: 'cards', freeSeats: 1), 20);
        [, $slotCount] = $this->read(new ItemFilter(engine: 'slot'), 2);
        [$mixed, $mixedCount] = $this->read(new ItemFilter(freeSeats: 1), 20);
        self::assertSame(['z-table'], $cards);
        self::assertSame($cards, $mixed);
        self::assertLessThanOrEqual($cardCount + $slotCount, $mixedCount, 'Use at most one extra batch for the excluded engine.');
    }

    public function testMixedPageMatchesPublicViewsButCannotRevealParticipation(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->add('a-slot', 'slot', 'classic', []);
        $s->add('b-wheel', 'roulette', 'european', []);
        $s->act('a-slot', $s->second, 'spin', ['stake' => 2]);
        $s->act('b-wheel', $s->second, 'bet', ['stake' => 20, 'pocket' => 8]);
        [$ids, $queries] = $this->read(new ItemFilter(), 20);
        self::assertSame(['a-slot', 'b-wheel', 'holdem-one'], $ids);
        self::assertSame(5, $queries);
        $views = $this->app->lobby->views;
        $actor = $this->app->players->access->current($s->second);
        $page = $views->search($actor, limit: 2);
        foreach ($page as $listing) {
            $public = $views->item($listing->id, AccessContext::spectator());
            self::assertSame($public->toArray(), $listing->toArray());
            self::assertTrue($listing->engine->busy);
            self::assertFalse($listing->accepting);
            self::assertSame(1, $listing->engine->data['participants']);
            self::assertNull($listing->engine->data['ownParticipation']);
            self::assertNull($listing->engine->data['session_id']);
            self::assertSame('1002', $views->item($listing->id, $actor)->engine->data['ownParticipation']);
        }
        self::assertSame(37, $page[1]->engine->data['pockets']);
        self::assertSame('holdem-one', $views->search($actor, after: $page[1]->id)[0]->id->value);
        $s->act('a-slot', $s->second, 'collect');
        $new = $views->search($actor, new ItemFilter(engine: 'slot'))[0];
        self::assertSame(1, $new->engine->data['rounds']);
        self::assertSame(0, $new->engine->data['participants']);
        self::assertTrue($new->accepting);
    }

    public function testWheelDetailReadsOneItemOneRoomAndOneValidatedInstance(): void
    {
        $this->table();
        $this->scenario->add('wheel', 'roulette', 'european', []);
        $pdo = $this->app->unit->connection();
        $counter = new MixedListingCounter();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MixedListingStatement::class, [$counter]]);
        try {
            $view = $this->app->lobby->views->item(new ItemId('wheel'), AccessContext::spectator());
            self::assertSame(37, $view->engine->data['pockets']);
            self::assertSame(3, $counter->queries);
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
    }

    public function testMismatchedProviderAndStaleRevisionAreRejected(): void
    {
        $this->table();
        $this->scenario->add('wheel', 'roulette', 'european', []);
        $pdo = $this->app->unit->connection();
        $pdo->exec("UPDATE demo_engines SET engine_id = 'slot' WHERE id = 'table-wheel'");
        $this->reject(fn (): array => $this->read(new ItemFilter(engine: 'roulette'), 1), DomainException::class);
        foreach ([true, false] as $available) {
            $filter = new ItemFilter(engine: 'roulette', available: $available);
            $this->reject(fn (): array => $this->read($filter, 1), DomainException::class);
        }
        $this->reject(fn (): PlacementView => $this->app->lobby->views->item(new ItemId('wheel'), AccessContext::spectator()),
            DomainException::class);
        $pdo->exec("UPDATE demo_engines SET engine_id = 'roulette', revision = revision + 1 WHERE id = 'table-wheel'");
        $this->reject(fn (): array => $this->read(new ItemFilter(engine: 'roulette'), 1), DomainException::class);
        foreach ([true, false] as $available) {
            $filter = new ItemFilter(engine: 'roulette', available: $available);
            $this->reject(fn (): array => $this->read($filter, 1), DomainException::class);
        }
        $this->reject(fn (): PlacementView => $this->app->lobby->views->item(new ItemId('wheel'), AccessContext::spectator()),
            DomainException::class);
    }
}
