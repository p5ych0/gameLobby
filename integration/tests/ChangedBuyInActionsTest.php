<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Storage\RecordKind;

final class ChangedBuyInActionsTest extends IntegrationTestCase
{
    public function testAnInvalidatedIndividualAmountRequiresLeavingAndChoosingAgain(): void
    {
        $s = $this->scenario;
        $id = new ItemId('individual');
        $s->seed();
        $s->add($id->value, fields: $this->terms(400));
        $s->open();
        $s->act($id->value, $s->second, 'join', ['seat' => 2, 'buy_in' => 400]);
        $s->act($id->value, $s->second, 'ready');
        self::assertSame(800, $s->balance($s->second)->reservedForPlay->units);

        $this->raiseMinimum($id);
        $this->assertChoiceRequired($id);

        $s->act($id->value, $s->second, 'leave');
        $next = $s->act($id->value, $s->second, 'join', ['seat' => 2, 'buy_in' => 500]);
        self::assertContains('ready', $next['engine']['data']['actions']);
        $guest = $this->app->players->access->current($s->second);
        self::assertArrayHasKey('ready', $this->app->lobby->commands->actions($id, $guest)->actions);
        $ready = $s->act($id->value, $s->second, 'ready');
        self::assertTrue($ready['engine']['data']['seats'][0]['ready']);
        self::assertSame(500, $ready['engine']['data']['seats'][0]['buy_in']);
        self::assertSame(1000, $s->balance($s->second)->reservedForPlay->units);
        self::assertSame(2000, $s->balance($s->second)->available->units);
        $holds = $this->app->players->store->scan(RecordKind::Reserve);
        self::assertEqualsCanonicalizing(['released', 'held'], array_column($holds, 'state'));
        (new LedgerAudit($this->app->players->store))->verify();
    }

    private function terms(int $minimum): array
    {
        return ['buyInChips' => ['min' => $minimum, 'max' => 1000], 'stackPolicy' => 'individual_buy_in', 'hands' => 1];
    }

    private function raiseMinimum(ItemId $id): void
    {
        $owner = $this->app->players->access->current($this->scenario->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $item = $this->app->lobby->views->item($id, $owner);
        $spec = new ItemSpec('cards', 'holdem', $this->terms(500));
        $change = new CommandEnvelope(new OperationId('raise-minimum'), $id->value, CommandKind::ConfigureItem,
            roomRevision: $room->revision, itemRevision: $item->revision, arguments: ['spec' => $spec->toArray()]);
        $this->app->commands->execute($this->scenario->first, $change);
    }

    private function assertChoiceRequired(ItemId $id): void
    {
        $s = $this->scenario;
        $guest = $this->app->players->access->current($s->second);
        $view = $this->app->lobby->views->item($id, $guest)->engine;
        $actions = $this->app->lobby->commands->actions($id, $guest)->actions;
        self::assertSame(500, $view->entry->minimum);
        self::assertSame(400, $view->data['seats'][0]['buy_in']);
        self::assertFalse($view->data['seats'][0]['ready']);
        self::assertSame(3000, $s->balance($s->second)->available->units);
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
        self::assertSame(['released'], array_column($this->app->players->store->scan(RecordKind::Reserve), 'state'));
        self::assertContains('leave', $view->data['actions']);
        self::assertArrayHasKey('leave', $actions);
        self::assertNotContains('ready', $view->data['actions']);
        self::assertArrayNotHasKey('ready', $actions);

        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->reject(fn (): array => $s->act($id->value, $s->second, 'ready', commandId: 'invalid-choice'), DomainException::class);
        self::assertSame($before, $digest->all());
    }
}
