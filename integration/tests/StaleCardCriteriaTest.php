<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Storage\Sql;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Policy\Unit;
use PHPUnit\Framework\Attributes\DataProvider;

final class StaleCardCriteriaTest extends IntegrationTestCase
{
    public static function criteria(): array
    {
        $cases = [];
        foreach (['cards', null] as $engine) {
            foreach ([true, null] as $available) {
                $prefix = ($engine ?? 'mixed') . '-' . ($available === true ? 'available' : 'any');
                $cases[$prefix . '-seats'] = [new ItemFilter(engine: $engine, available: $available, freeSeats: 1)];
                $cases[$prefix . '-entry'] = [new ItemFilter(engine: $engine, available: $available,
                    entryAmount: 600, entryUnit: Unit::WholeChips)];
                $cases[$prefix . '-combined'] = [new ItemFilter(engine: $engine, available: $available,
                    freeSeats: 1, entryAmount: 600, entryUnit: Unit::WholeChips)];
            }
        }

        return $cases;
    }

    #[DataProvider('criteria')]
    public function testAnOutdatedListingMustNotSilentlyExcludeAnOtherwiseEligibleTable(ItemFilter $filter): void
    {
        $this->table();
        $views = $this->app->lobby->views;
        $actor = AccessContext::spectator();
        self::assertCount(1, $views->search($actor, $filter));
        // Simulated inconsistent listing in the disposable integration database only.
        $this->app->unit->run(function (): void {
            (new Sql($this->app->unit))->execute("UPDATE game_tables SET listing =
                listing || jsonb_build_object('revision', revision - 1, 'freeSeats', 0, 'entry', NULL)
                WHERE id = 'table-holdem-one'");
        });
        $control = new ItemFilter(engine: 'cards', available: true);
        $this->reject(fn (): array => $views->search($actor, $control), DomainException::class);
        $this->reject(fn (): array => $views->search($actor, $filter), DomainException::class);
    }

    #[DataProvider('criteria')]
    public function testMissingPublicTableReachesConsistencyValidation(ItemFilter $filter): void
    {
        $this->table();
        $this->app->unit->connection()->exec("DELETE FROM game_tables WHERE id = 'table-holdem-one'");
        $this->reject(fn (): array => $this->app->lobby->views->search(AccessContext::spectator(), $filter), DomainException::class);
    }

    public function testValidNonMatchingRowsStillGiveAnEmptyPage(): void
    {
        $this->table();
        foreach ([new ItemFilter(freeSeats: 100), new ItemFilter(entryAmount: 500, entryUnit: Unit::WholeChips),
            new ItemFilter(entryAmount: 600, entryUnit: Unit::HalfChips)] as $filter) {
            self::assertSame([], $this->app->lobby->views->search(AccessContext::spectator(), $filter));
        }
    }
}
