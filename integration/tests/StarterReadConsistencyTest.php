<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use PDO;
use PDOStatement;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\PlayerReadBarrierStatement;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Catalog\PlacementView;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;
use PHPUnit\Framework\Attributes\DataProvider;

final class StarterReadConsistencyTest extends IntegrationTestCase
{
    public static function transitions(): array
    {
        return [
            'suspend' => [ProfileStatus::Active, ProfileStatus::Blocked, false],
            'restore' => [ProfileStatus::Blocked, ProfileStatus::Active, false],
            'owner viewing own table' => [ProfileStatus::Active, ProfileStatus::Blocked, true],
        ];
    }

    #[DataProvider('transitions')]
    public function testAnEmptyOpenTableGivesOneAnswerToAFundedViewer(ProfileStatus $before, ProfileStatus $after, bool $own): void
    {
        $this->table();
        $s = $this->scenario;
        $this->app->players->profiles->changeStatus($s->first->player, $before);
        $player = $own ? $s->first : $s->second;
        $viewer = $this->app->players->access->current($player);
        $view = $this->duringStatusChange($viewer, $after);
        self::assertSame($before === ProfileStatus::Active, $view->accepting);
        self::assertSame($view->accepting, in_array('join', $view->engine->data['actions'], true));
        $next = $this->app->lobby->views->item($view->id, $viewer);
        self::assertSame($after === ProfileStatus::Active, $next->accepting);
        self::assertSame($next->accepting, in_array('join', $next->engine->data['actions'], true));
        $instance = $this->app->cards->provider->restore($next->engine->id);
        self::assertSame($next->accepting, isset($instance->availableActions($viewer)->actions['join']));
        self::assertSame(0, $s->balance($player)->reservedForPlay->units);
    }

    public function testSeatedStarterUsesTheSameProfileForPreparationAndStart(): void
    {
        $this->table();
        $this->ready();
        $viewer = $this->app->players->access->current($this->scenario->first);
        $view = $this->duringStatusChange($viewer, ProfileStatus::Blocked);
        self::assertTrue($view->accepting);
        self::assertContains('unready', $view->engine->data['actions']);
        self::assertContains('start', $view->engine->data['actions']);
        $next = $this->app->lobby->views->item($view->id, $viewer);
        self::assertFalse($next->accepting);
        self::assertNotContains('unready', $next->engine->data['actions']);
        self::assertNotContains('start', $next->engine->data['actions']);
    }

    private function duringStatusChange(AccessContext $viewer, ProfileStatus $after): PlacementView
    {
        $owner = $this->scenario->first->player;
        $other = new Application((new Connection())->open(), $this->app->clock);
        $reads = 0;
        $change = static function () use (&$reads, $other, $owner, $after): void {
            if (++$reads === 1) {
                $other->players->profiles->changeStatus($owner, $after);
            }
        };
        $db = $this->app->unit->connection();
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PlayerReadBarrierStatement::class, [RecordKind::Profile, $owner->value, $change]]);
        $id = new ItemId('holdem-one');
        try {
            $view = $this->app->lobby->views->item($id, $viewer);
        } finally {
            $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertSame(1, $reads);

        return $view;
    }

    public function testUnreadyPinsTheStarterProfileThroughTheOuterCommit(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->act('holdem-one', $s->second, 'join', ['seat' => 2]);
        $s->act('holdem-one', $s->second, 'ready');
        $other = (new Connection())->open();
        $probe = $other->prepare('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))');
        $key = json_encode(['player-profile', $s->first->player->value], JSON_THROW_ON_ERROR);
        $this->app->unit->run(static function () use ($s, $probe, $key): void {
            $s->act('holdem-one', $s->second, 'unready');
            $probe->execute([$key]);
            self::assertFalse($probe->fetchColumn());
        });
        $probe->execute([$key]);
        self::assertTrue($probe->fetchColumn());
    }
}
