<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use Closure;
use DomainException;
use PDO;
use PDOStatement;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\AdvisoryBarrierStatement;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\PlacementReadBarrierStatement;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\ItemStatus;
use P5ych0\GameLobby\Catalog\PlacementView;
use P5ych0\GameLobby\Engine\ActionList;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class PlacementReadConsistencyTest extends IntegrationTestCase
{
    private Application $other;
    private ItemId $id;
    private AccessContext $guest;
    private AccessContext $owner;

    private function prepare(int $chips): void
    {
        $this->table($chips);
        $this->other = new Application((new Connection())->open(), $this->app->clock);
        $this->id = new ItemId('holdem-one');
        $this->guest = $this->app->players->access->current($this->scenario->second);
        $this->owner = $this->other->players->access->current($this->scenario->first);
    }

    public static function transitions(): array
    {
        return [
            'pause funded' => [false, 800, false],
            'reopen funded' => [true, 800, true],
            'pause short' => [false, 700, true],
            'reopen short' => [true, 700, false],
        ];
    }

    #[DataProvider('transitions')]
    public function testSeatedGuestReconfirmsOnlyOnAnOpenPlacement(bool $reopen, int $chips, bool $nested): void
    {
        $this->prepare($chips);
        $this->scenario->act($this->id->value, $this->scenario->second, 'join', ['seat' => 2]);
        $this->raiseContribution();
        $room = $this->other->lobby->views->room(new RoomId('mixed'), $this->owner);
        $rooms = $this->other->lobby->rooms;
        if ($reopen) {
            $room = $rooms->pause($room->id, $room->revision, $this->owner);
        }
        $during = $this->during(function () use ($reopen, $rooms, $room): void {
            if ($reopen) {
                $rooms->open($room->id, $room->revision, $this->owner);
            } else {
                $rooms->pause($room->id, $room->revision, $this->owner);
            }
        }, $nested);
        $next = $this->view();
        self::assertSame($reopen, $next->accepting);
        foreach ([$during, $next] as $view) {
            $data = $view->engine->data;
            self::assertContains('leave', $data['actions']);
            self::assertSame($view->accepting && $chips === 800, in_array('ready', $data['actions'], true));
            self::assertSame($view->accepting && $chips < 800, isset($data['funding_requirement']));
            if (isset($data['funding_requirement'])) {
                self::assertSame('ready', $data['funding_requirement']['action']);
                self::assertSame(200, $data['funding_requirement']['deficit']);
            }
        }
    }

    public static function scopes(): array
    {
        return ['standalone' => [false], 'nested' => [true]];
    }

    #[DataProvider('scopes')]
    public function testConcurrentTermsApplyToBothPlacementAndOffer(bool $nested): void
    {
        $this->prepare(700);
        $s = $this->scenario;
        $command = $s->envelope($this->id->value, $s->second, 'join', ['seat' => 2]);
        $during = $this->during($this->raiseContribution(...), $nested);
        $next = $this->view();
        self::assertSame(800, $next->spec->fields['buyInChips']);
        foreach ([$during, $next] as $view) {
            $data = $view->engine->data;
            $raised = $view->spec->fields['buyInChips'] === 800;
            self::assertSame(!$raised, in_array('join', $data['actions'], true));
            self::assertSame($raised, isset($data['funding_requirement']));
            if ($raised) {
                self::assertSame('join', $data['funding_requirement']['action']);
                self::assertSame(1600, $data['funding_requirement']['required']);
            }
        }
        $this->reject(fn (): array => $this->app->commands->execute($s->second, $command), DomainException::class);
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
    }

    private function raiseContribution(): void
    {
        $room = $this->other->lobby->views->room(new RoomId('mixed'), $this->owner);
        $item = $this->other->lobby->views->item($this->id, $this->owner);
        $spec = new ItemSpec('cards', 'holdem', ['buyInChips' => 800, 'hands' => 1]);
        $this->other->lobby->items->configure($this->id, $room->revision, $item->revision, $spec, $this->owner);
    }

    #[DataProvider('scopes')]
    public function testRemovedPlacementCannotAppearActiveWithAClosedTable(bool $nested): void
    {
        $this->prepare(700);
        $this->scenario->add('backup');
        $room = $this->other->lobby->views->room(new RoomId('mixed'), $this->owner);
        $item = $this->view();
        $during = $this->during(function () use ($room, $item): void {
            $this->other->lobby->items->remove($this->id, $room->revision, $item->revision, $this->owner);
        }, $nested);
        $next = $this->view();
        self::assertSame(ItemStatus::Removed, $next->status);
        foreach ([$during, $next] as $view) {
            $active = $view->status === ItemStatus::Active;
            self::assertSame($active, $view->accepting);
            self::assertSame($active, in_array('join', $view->engine->data['actions'], true));
            self::assertSame(!$active, $view->engine->closed);
            self::assertArrayNotHasKey('funding_requirement', $view->engine->data);
        }
    }

    private function view(): PlacementView
    {
        return $this->app->lobby->views->item($this->id, $this->guest);
    }

    private function during(Closure $change, bool $nested): PlacementView
    {
        $fired = false;
        $once = static function () use (&$fired, $change): void {
            if (!$fired) {
                $fired = true;
                $change();
            }
        };
        $unit = $this->app->unit;
        $pdo = $unit->connection();
        $active = $pdo->inTransaction();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PlacementReadBarrierStatement::class, [$once]]);
        try {
            $view = $nested ? $unit->run($this->view(...)) : $this->view();
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertTrue($fired);
        self::assertSame($active, $pdo->inTransaction());

        return $view;
    }

    public function testAnItemOnlyRevisionChangeIsDetectedInsideAnExistingPdoTransaction(): void
    {
        $this->prepare(700);
        $before = $this->view();
        $room = $this->other->lobby->views->room(new RoomId('mixed'), $this->owner);
        $s = new Scenario($this->other);
        $pdo = $this->app->unit->connection();
        $pdo->beginTransaction();
        try {
            $during = $this->during(function () use ($s): void {
                $s->act($this->id->value, $s->second, 'join', ['seat' => 2]);
            }, false);
            self::assertTrue($pdo->inTransaction());
            self::assertSame('read committed', $pdo->query('SHOW transaction_isolation')->fetchColumn());
        } finally {
            $pdo->rollBack();
        }
        $next = $this->view();
        self::assertSame($room->revision, $this->other->lobby->views->room($room->id, $this->owner)->revision);
        self::assertGreaterThan($before->revision, $next->revision);
        foreach ([$during, $next] as $view) {
            $joined = $view->revision === $next->revision;
            self::assertSame($joined, in_array('ready', $view->engine->data['actions'], true));
            self::assertSame(!$joined, in_array('join', $view->engine->data['actions'], true));
        }
    }

    public function testRepeatedRoomChangesStopAfterBoundedRetriesAndPreserveTheCaller(): void
    {
        $this->prepare(700);
        $calls = 0;
        $toggle = function () use (&$calls): void {
            self::assertLessThanOrEqual(3, ++$calls);
            $room = $this->other->lobby->views->room(new RoomId('mixed'), $this->owner);
            if ($calls % 2 === 1) {
                $this->other->lobby->rooms->pause($room->id, $room->revision, $this->owner);
            } else {
                $this->other->lobby->rooms->open($room->id, $room->revision, $this->owner);
            }
        };
        $unit = $this->app->unit;
        $pdo = $unit->connection();
        $unit->run(function () use ($pdo, $toggle, $unit): void {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PlacementReadBarrierStatement::class, [$toggle]]);
            try {
                $read = fn (): ActionList => $this->app->lobby->commands->actions($this->id, $this->guest);
                $this->reject($read, DomainException::class);
            } finally {
                $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
            }
            $unit->requireWrite();
            self::assertTrue($pdo->inTransaction());
            self::assertFalse($this->view()->accepting);
        });
        self::assertSame(3, $calls);
        self::assertFalse($pdo->inTransaction());
    }

    public function testReadDuringPlayTakesNoEngineLocksAndLeavesOuterTransactionIntact(): void
    {
        $this->prepare(1500);
        $this->scenario->start();
        $unit = $this->app->unit;
        $pdo = $unit->connection();
        $locks = [];
        $record = static function (string $key) use (&$locks): void {
            $locks[] = $key;
        };
        $read = function (): void {
            self::assertTrue($this->view()->engine->busy);
            self::assertNotEmpty($this->app->lobby->commands->actions($this->id, $this->guest)->actions);
        };
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AdvisoryBarrierStatement::class, [$record]]);
        try {
            $read();
            $unit->readSnapshot($read);
            $unit->run(static function () use ($pdo, $read, $unit): void {
                $isolation = $pdo->query('SHOW transaction_isolation')->fetchColumn();
                $read();
                self::assertTrue($pdo->inTransaction());
                self::assertSame($isolation, $pdo->query('SHOW transaction_isolation')->fetchColumn());
                $unit->requireWrite();
            });
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertSame([], $locks);
        self::assertFalse($pdo->inTransaction());
    }

    public function testFailedProjectionLeavesOuterWritesSubjectToRollback(): void
    {
        $this->prepare(1500);
        $unit = $this->app->unit;
        $unit->faults->arm('before-commit');
        $this->view();
        $this->reject(function () use ($unit): void {
            $unit->run(function (): void {
                $views = $this->app->lobby->views;
                $this->reject(fn (): PlacementView => $views->item(new ItemId('missing'), $this->guest), DomainException::class);
                $room = $views->room(new RoomId('mixed'), $this->owner);
                $this->app->lobby->rooms->pause($room->id, $room->revision, $this->owner);
                self::assertFalse($this->view()->accepting);
            });
        }, RuntimeException::class);
        self::assertTrue($this->view()->accepting);
    }
}
