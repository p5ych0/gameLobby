<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Catalog\ItemStatus;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\PolicyViolation;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;

final class RemovalSettlementTest extends IntegrationTestCase
{
    private function change(CommandKind $kind): CommandEnvelope
    {
        $owner = $this->app->players->access->current($this->scenario->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $item = $this->app->lobby->views->item(new ItemId('holdem-one'), $owner);
        $next = new ItemSpec('cards', 'holdem', ['buyInChips' => 700, 'hands' => 1]);

        return new CommandEnvelope(new OperationId($kind->value), 'holdem-one', $kind, roomRevision: $room->revision,
            itemRevision: $item->revision, arguments: $kind === CommandKind::ConfigureItem ? ['spec' => $next->toArray()] : []);
    }

    public function testNeitherDirectClosureNorManagedRemovalCanBypassTheLastTableQuota(): void
    {
        $this->table();
        $s = $this->scenario;
        $started = $s->start();
        self::assertNotContains('close', $started['engine']['data']['actions']);
        $this->app->commands->execute($s->first, $this->change(CommandKind::ConfigureItem));
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->reject(fn (): array => $s->act('holdem-one', $s->first, 'close'), DomainException::class);
        $this->reject(fn (): array => $this->app->commands->execute($s->first, $this->change(CommandKind::RemoveItem)),
            PolicyViolation::class);
        self::assertSame($before, $digest->all());
        $this->settle();
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        self::assertSame('waiting', $table->status()->value);
        self::assertSame(700, $table->config()->funding->buyIn);
    }

    public function testQuotaCheckedRemovalDiscardsDeferredTermsAndSettlesExactlyOnce(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->add('replacement');
        $s->start();
        $this->app->commands->execute($s->first, $this->change(CommandKind::ConfigureItem));
        $repo = new CatalogRepository(new PgCatalogStore($this->app->unit));
        $id = new ItemId('holdem-one');
        self::assertNotNull($repo->item($id)->pending);
        $remove = $this->change(CommandKind::RemoveItem);
        $receipt = $this->app->commands->execute($s->first, $remove);
        self::assertSame($receipt, $this->app->commands->execute($s->first, $remove));
        self::assertSame(ItemStatus::Draining, $repo->item($id)->status);
        self::assertNull($repo->item($id)->pending);
        $this->settle();
        self::assertSame(ItemStatus::Removed, $repo->item($id)->status);
        $table = $this->app->cards->runtime->store->find('table-holdem-one');
        self::assertSame('closed', $table->status()->value);
        self::assertSame(600, $table->config()->funding->buyIn);
    }

    public function testRejectPolicyThatWouldLeaveNoEligibleTableAfterPayout(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->start();
        $owner = $this->app->players->access->current($s->first);
        $room = $this->app->lobby->views->room(new RoomId('mixed'), $owner);
        $policy = $room->policy->toArray();
        $policy['engines']['cards']['profiles']['holdem']['constraints']['buyInChips']['min'] = 700;
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->reject(fn (): mixed => $this->app->lobby->rooms->configure($room->id, $room->revision, $owner,
            RoomPolicy::fromArray($policy)), PolicyViolation::class);
        self::assertSame($before, $digest->all());
        $this->settle();
        $item = $this->app->lobby->views->item(new ItemId('holdem-one'), $owner);
        self::assertSame(ItemStatus::Active, $item->status);
        self::assertTrue($item->accepting);
        self::assertSame(600, $item->spec->fields['buyInChips']);
    }

    private function settle(): void
    {
        $s = $this->scenario;
        $terminal = $s->act('holdem-one', $s->first, 'act', ['action' => 'fold', 'arguments' => []]);
        $match = $terminal['engine']['data']['match_id'];
        $this->app->settlements->run($match);
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->app->settlements->run($match);
        self::assertSame($before, $digest->all());
        self::assertSame([], $this->app->cards->runtime->jobs->pending());
        self::assertSame(2990, $s->balance($s->first)->available->units);
        self::assertSame(3010, $s->balance($s->second)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForPlay->units);
        self::assertSame(0, $s->balance($s->second)->reservedForPlay->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }
}
