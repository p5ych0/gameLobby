<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use PDO;
use PDOStatement;
use P5ych0\CardGames\Table\Table;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\RestoredCatalogAudit;
use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\MixedListingCounter;
use P5ych0\GameIntegration\Tests\Support\MixedListingStatement;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Catalog\ItemStatus;
use P5ych0\GameLobby\Catalog\RoomItem;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\LobbyId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredCatalogTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string INVALID = 'Invalid restored card table placement.';

    public static function emptyTableCases(): array
    {
        return [
            'catalogue points to absent table' => ["DELETE FROM game_tables WHERE id='table-holdem-one'"],
            'table lost its catalogue item' => ["DELETE FROM catalog_records WHERE kind='item' AND id='holdem-one'"],
            'table lost its placement' => ["DELETE FROM catalog_records WHERE kind='placement' AND document::json->>'item'='holdem-one'"],
            'missing room' => ["DELETE FROM catalog_records WHERE kind='room'"],
            'missing lobby' => ["DELETE FROM catalog_records WHERE kind='lobby'"],
            'unreadable lobby' => ["UPDATE catalog_records SET document=jsonb_set(document::jsonb,'{name}','5')::text WHERE kind='lobby'"],
            'item metadata assigned to another engine' => ["UPDATE catalog_records SET engine_id='slot' WHERE kind='item'"],
            'item metadata assigned to another instance' => ["UPDATE catalog_records SET instance_id='other' WHERE kind='item'"],
            'item metadata assigned to another room' => ["UPDATE catalog_records SET room_id='other' WHERE kind='item'"],
            'binding to a different item' => ["UPDATE catalog_records SET document='{\"item\":\"other\"}' WHERE kind='placement'"],
            'two bindings' => ["INSERT INTO catalog_records (kind,id,document) SELECT kind,'other',document FROM catalog_records WHERE kind='placement'"],
            'binding key' => ["UPDATE catalog_records SET id='other' WHERE kind='placement'"],
            'binding revision' => ["UPDATE catalog_records SET revision=1 WHERE kind='placement'"],
            'wrong room identity' => ["UPDATE catalog_records SET document=jsonb_set(document::jsonb,'{id}','\"another\"')::text WHERE kind='room'"],
            'reserved after commit' => ["UPDATE catalog_records SET document=jsonb_set(document::jsonb,'{status}','\"reserved\"')::text WHERE kind='item'"],
            'uncommitted item revision' => ["UPDATE catalog_records SET revision=0, document=jsonb_set(document::jsonb,'{revision}','0')::text WHERE kind='item'"],
            'closed room with active table' => ["UPDATE catalog_records SET document=jsonb_set(document::jsonb,'{status}','\"closed\"')::text WHERE kind='room'"],
            'waiting but draining' => ["UPDATE catalog_records SET document=jsonb_set(document::jsonb,'{status}','\"draining\"')::text WHERE kind='item'"],
            'waiting but removed' => ["UPDATE catalog_records SET document=jsonb_set(document::jsonb,'{status}','\"removed\"')::text WHERE kind='item'"],
            'active but refusing entry' => ["UPDATE catalog_records SET document=jsonb_set(document::jsonb,'{accepting}','false')::text WHERE kind='item'"],
            'terms differ from table' => ["UPDATE catalog_records SET document=jsonb_set(document::jsonb,
                '{terms,spec,fields,buyInChips}', '700')::text WHERE kind='item'"],
            'wrong numeric type' => ["UPDATE catalog_records SET document=replace(document, '\"buyInChips\":600', '\"buyInChips\":600.0') WHERE kind='item'"],
            'engine not allowed' => ["UPDATE catalog_records SET document=(document::jsonb #- '{policy,engines,cards}')::text WHERE kind='room'"],
            'policy requires more chips' => ["UPDATE catalog_records SET document=jsonb_set(document::jsonb,
                '{policy,engines,cards,profiles,holdem,constraints,buyInChips,min}', '700')::text WHERE kind='room'"],
            'policy requirements differ' => ["UPDATE catalog_records SET document=(document::jsonb #- '{policy,required,profileActive}')::text WHERE kind='room'"],
            'missing mode' => ["UPDATE catalog_records SET document=(document::jsonb #- '{terms,spec,fields,mode}')::text WHERE kind='item'"],
            'unknown option' => ["UPDATE catalog_records SET document=jsonb_set(document::jsonb,
                '{terms,spec,fields,unknown}', '2')::text WHERE kind='item'"],
        ];
    }

    #[DataProvider('emptyTableCases')]
    public function testNewHostedTableNeedsBothSidesOfPlacement(string $sql): void
    {
        $this->table();
        $db = $this->app->unit->connection();
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(0, $db->query('SELECT count(*) FROM work_schedule')->fetchColumn());
        self::assertSame(1, $db->query("SELECT count(*) FROM game_tables WHERE match_id IS NULL AND document::json->>'history'='[]'")->fetchColumn());
        self::assertSame(1, $db->exec($sql));
        $this->rejectRestore((new RestoredCatalogAudit($this->app->unit))->verify(...), self::INVALID);
        $this->rejectRestore($audit->verify(...), self::INVALID);
    }

    public function testNewTableCanBeListedReadAndJoinedOnAnotherConnection(): void
    {
        $this->table();
        $this->app = new Application((new Connection())->open(), $this->app->clock);
        $s = new Scenario($this->app);
        $unit = $this->app->unit;
        $audit = new RestoredDatabaseAudit($unit);
        $this->acceptRestore($audit->verify(...));
        $db = $unit->connection();
        self::assertSame(0, $db->query('SELECT count(*) FROM work_schedule')->fetchColumn());
        $actor = $this->app->players->access->current($s->second);
        $views = $this->app->lobby->views;
        $page = $views->search($actor, new ItemFilter(engine: 'cards', available: true));
        self::assertCount(1, $page);
        self::assertSame('holdem-one', $page[0]->id->value);
        $item = $views->item($page[0]->id, $actor);
        self::assertSame('table-holdem-one', $item->engine->id->value);
        self::assertTrue($item->accepting);
        self::assertContains('join', $item->engine->data['actions']);
        $s->act('holdem-one', $s->second, 'join', ['seat' => 2]);
        self::assertSame(1200, $s->balance($s->second)->reservedForPlay->units);
        self::assertSame('table-holdem-one', $db->query("SELECT subject FROM work_schedule WHERE kind='maintenance'")->fetchColumn());
        $this->acceptRestore($audit->verify(...));
    }

    public function testSuspensionReopeningAndDrainingPreserveThePlacementUntilAndAfterRemoval(): void
    {
        $s = $this->scenario;
        $s->seed();
        $s->add();
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $s->open();
        $lobby = $this->app->lobby;
        $owner = $this->app->players->access->current($s->first);
        $room = $lobby->views->room(new RoomId('mixed'), $owner);
        $paused = $lobby->rooms->pause($room->id, $room->revision, $owner);
        $this->acceptRestore($audit->verify(...));
        $policy = $room->policy->toArray();
        $policy['engines']['cards']['profiles']['holdem']['constraints']['buyInChips']['min'] = 700;
        $restricted = $lobby->rooms->configure($room->id, $paused->revision, $owner, RoomPolicy::fromArray($policy));
        $id = new ItemId('holdem-one');
        self::assertSame(ItemStatus::Suspended, $lobby->views->item($id, $owner)->status);
        $this->acceptRestore($audit->verify(...));
        $restored = $lobby->rooms->configure($room->id, $restricted->revision, $owner, $room->policy);
        $lobby->rooms->open($room->id, $restored->revision, $owner);
        self::assertSame(ItemStatus::Active, $lobby->views->item($id, $owner)->status);
        $match = $this->finish();
        $lobby->rooms->close($room->id, $lobby->views->room($room->id, $owner)->revision, $owner);
        self::assertSame(ItemStatus::Draining, $lobby->views->item($id, $owner)->status);
        $this->acceptRestore($audit->verify(...));
        $this->app->settlements->run($match);
        self::assertSame(ItemStatus::Removed, $lobby->views->item($id, $owner)->status);
        $this->acceptRestore($audit->verify(...));
    }

    public function testStandaloneCardTableMayShareItsLocalIdWithAnotherEngine(): void
    {
        $this->table();
        $this->scenario->add('other', 'slot', 'classic', []);
        $store = $this->app->cards->runtime->store;
        $template = $store->find('table-holdem-one');
        $unit = $this->app->unit;
        $unit->run(fn (): mixed => $store->insert(new Table('table-other', $template->ownerId, $template->config())));
        $audit = new RestoredDatabaseAudit($unit);
        $this->acceptRestore($audit->verify(...));
        $insert = $unit->connection()->prepare("INSERT INTO catalog_records(kind,id,document) VALUES ('placement', ?, ?)");
        $insert->execute([RoomItem::placementKey('cards', 'table-other'), '{"item":"other"}']);
        self::assertSame(1, $insert->rowCount());
        $this->rejectRestore($audit->verify(...), self::INVALID);
    }

    public function testRemovedPlacementStillNeedsReadableFrozenTerms(): void
    {
        $this->table();
        $owner = $this->app->players->access->current($this->scenario->first);
        $lobby = $this->app->lobby;
        $room = $lobby->views->room(new RoomId('mixed'), $owner);
        $lobby->rooms->close($room->id, $room->revision, $owner);
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec("UPDATE catalog_records SET document=jsonb_set(document::jsonb,
            '{terms,spec,fields,unknown}', '2')::text WHERE kind='item'"));
        $this->rejectRestore($audit->verify(...), self::INVALID);
    }

    public function testAnotherEngineWithTheSameIdCannotReplaceTheCardTable(): void
    {
        $this->table();
        $lobby = $this->app->lobby;
        $actor = $this->app->players->access->current($this->scenario->first);
        $room = $lobby->views->room(new RoomId('mixed'), $actor);
        $lobby->items->add($room->id, $room->revision, new ItemId('wheel'), new InstanceId('table-holdem-one'),
            new ItemSpec('roulette', 'european', []), $actor);
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec('DELETE FROM game_tables'));
        $this->rejectRestore($audit->verify(...), self::INVALID);
    }

    public function testBindingCannotOutliveBothItsTableAndItem(): void
    {
        $this->table();
        $db = $this->app->unit->connection();
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $db->exec('DELETE FROM game_tables'));
        self::assertSame(1, $db->exec("DELETE FROM catalog_records WHERE kind='item'"));
        $this->rejectRestore($audit->verify(...), self::INVALID);
    }

    public function testHostedReceiptRulesOutAStandaloneTableAfterLosingBothCatalogueRecords(): void
    {
        $this->table();
        $db = $this->app->unit->connection();
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(2, $db->exec("DELETE FROM catalog_records WHERE kind IN ('item', 'placement')"));
        $this->rejectRestore($audit->verify(...), self::INVALID);
        self::assertSame(1, $db->exec('DELETE FROM game_tables'));
        $this->rejectRestore($audit->verify(...), self::INVALID);
    }

    public function testCardPlacementCannotMoveToAnotherRoomOfTheSameOwner(): void
    {
        $this->table();
        $owner = $this->app->players->access->current($this->scenario->first);
        $lobby = $this->app->lobby;
        $room = $lobby->views->room(new RoomId('mixed'), $owner);
        $lobby->rooms->create(new RoomId('other'), $room->lobbyId, 'Other', $room->policy, $owner);
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec("UPDATE catalog_records SET room_id='other',
            document=jsonb_set(document::jsonb, '{room}', '\"other\"')::text WHERE kind='item'"));
        $this->rejectRestore($audit->verify(...), self::INVALID);
    }

    public function testSecondBatchIsReadWithoutPerTableQueries(): void
    {
        $s = $this->scenario;
        $s->seed();
        $owner = $this->app->players->access->current($s->first);
        $policy = $this->app->lobby->views->room(new RoomId('mixed'), $owner)->policy->toArray();
        $policy['quota']['max'] = 33;
        $policy['engines']['cards']['quota']['max'] = 33;
        $this->app->lobby->rooms->create(new RoomId('wide'), new LobbyId('demo-lobby'), 'Wide', RoomPolicy::fromArray($policy), $owner);
        for ($index = 1; $index <= 33; ++$index) {
            $s->add('card-' . $index, roomId: 'wide');
        }
        $s->open('wide');
        $audit = new RestoredCatalogAudit($this->app->unit);
        $db = $this->app->unit->connection();
        $counter = new MixedListingCounter();
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MixedListingStatement::class, [$counter]]);
        try {
            $audit->verify();
        } finally {
            $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertSame(5, $counter->queries);
        self::assertSame(1, $db->exec("DELETE FROM catalog_records WHERE kind='placement' AND document::json->>'item'='card-33'"));
        $this->rejectRestore($audit->verify(...), self::INVALID);
    }

    public function testBothUnitAndExternalTransactionsKeepTheirOwner(): void
    {
        $unit = $this->app->unit;
        $audit = new RestoredCatalogAudit($unit);
        $unit->run(function () use ($unit, $audit): void {
            $this->reject($audit->verify(...), DomainException::class);
            self::assertTrue($unit->writing());
        });
        $db = $unit->connection();
        $db->beginTransaction();
        try {
            $this->reject($audit->verify(...), DomainException::class);
            self::assertTrue($db->inTransaction());
        } finally {
            $db->rollBack();
        }
    }

    public static function cardProfiles(): array
    {
        return [
            ['holdem', 2, ['buyInChips' => ['min' => 400, 'max' => 900], 'stackPolicy' => 'individual_buy_in']],
            ['blackjack', 1, ['mode' => 'practice']],
            ['ochko', 2, []],
            ['preferans-sochi', 3, []],
            ['preferans-leningrad', 3, []],
            ['durak', 2, []],
            ['durak-transfer', 2, []],
            ['trainer', 3, []],
        ];
    }

    #[DataProvider('cardProfiles')]
    public function testAHostCanPlaceEachSupportedProfileWithoutACommandReceipt(string $profile, int $players, array $fields): void
    {
        $s = $this->scenario;
        $s->seed();
        $lobby = $this->app->lobby;
        $owner = $this->app->players->access->current($s->first);
        $policy = $lobby->policies->parse(['id' => 'profiles', 'visibility' => 'public',
            'minItems' => 1, 'maxItems' => 1, 'engines' => ['cards' => ['minItems' => 1, 'maxItems' => 1,
                'profiles' => [$profile => ['players' => [$players]]]]]]);
        $room = $lobby->rooms->create(new RoomId('profiles'), new LobbyId('demo-lobby'), 'Profiles', $policy, $owner);
        $lobby->items->add($room->id, $room->revision, new ItemId('non-ascii'), new InstanceId('гра/α'),
            new ItemSpec('cards', $profile, $fields), $owner);
        self::assertSame(0, $this->app->unit->connection()->query('SELECT count(*) FROM command_receipts')->fetchColumn());
        $this->acceptRestore((new RestoredDatabaseAudit($this->app->unit))->verify(...));
    }
}
