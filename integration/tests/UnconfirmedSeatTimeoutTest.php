<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Storage\RecordKind;

final class UnconfirmedSeatTimeoutTest extends IntegrationTestCase
{
    public function testSilentGuestShouldEventuallyReleaseSeatAfterInvalidatedBuyIn(): void
    {
        $id = $this->prepareGuest();
        $s = $this->scenario;
        $fields = ['buyInChips' => ['min' => 500, 'max' => 1000], 'stackPolicy' => 'individual_buy_in', 'hands' => 1];

        $owner = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $item = $this->app->lobby->views->item($id, $owner);
        $spec = new ItemSpec('cards', 'holdem', $fields);
        $this->app->commands->execute($s->first, new CommandEnvelope(new OperationId('raise-minimum'),
            $id->value, CommandKind::ConfigureItem, roomRevision: $room->revision, itemRevision: $item->revision,
            arguments: ['spec' => $spec->toArray()]));
        $view = $this->app->lobby->views->item($id, $owner)->engine;
        self::assertSame(500, $view->entry->minimum);
        self::assertSame(400, $view->data['seats'][0]['buy_in']);
        self::assertFalse($view->data['seats'][0]['ready']);
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);

        $table = $this->app->cards->runtime->store->find('table-individual');
        self::assertSame($this->app->clock->now() + 600, $table->seats()[0]->confirmationUntil);
        $deadline = $this->app->unit->connection()->query("SELECT deadline FROM work_schedule WHERE subject = 'table-individual'")->fetchColumn();
        self::assertSame($this->app->clock->now() + 600, (int) $deadline);
        // A restarted host checks both sides of the inclusive deadline, then repeats maintenance.
        foreach ([599, 600, 601, 86400] as $offset) {
            $app = new Application($this->app->unit->connection(), new Clock($this->app->clock->now() + $offset));
            $maintenance = new TableMaintenance($app->cards->runtime, new CatalogRepository(new PgCatalogStore($app->unit)));
            $maintenance->expire($id);
            self::assertCount($offset < 600 ? 1 : 0, $app->cards->runtime->store->find('table-individual')->seats());
        }
        self::assertSame(['released'], array_column($app->players->store->scan(RecordKind::Reserve), 'state'));
        $view = $app->lobby->views->item($id, $app->players->access->current($s->first))->engine;
        // Proposed liveness requirement. WAITING.md currently defines no deadline for a seat without a hold.
        self::assertSame([], array_column($view->data['seats'], 'number'), 'Seat still occupied after 24 hours.');
    }

    private function prepareGuest(): ItemId
    {
        $s = $this->scenario;
        $id = new ItemId('individual');
        $fields = ['buyInChips' => ['min' => 400, 'max' => 1000], 'stackPolicy' => 'individual_buy_in', 'hands' => 1];
        $s->seed();
        $s->add($id->value, fields: $fields);
        $s->open();
        $s->act($id->value, $s->second, 'join', ['seat' => 2, 'buy_in' => 400]);
        $s->act($id->value, $s->second, 'ready');
        self::assertSame(800, $s->balance($s->second)->reservedForPlay->units);

        return $id;
    }
}
