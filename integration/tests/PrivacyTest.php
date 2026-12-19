<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use InvalidArgumentException;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Profile\ProfileStatus;

final class PrivacyTest extends IntegrationTestCase
{
    public function testMalformedEnvelopeCannotReachTheEngineOrRecordAReceipt(): void
    {
        $this->table();
        $actor = $this->scenario->first;
        $command = $this->scenario->envelope('holdem-one', $actor, 'join', ['seat' => 2]);
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        foreach (['action' => [], 'instanceId' => false, 'arguments' => 'join'] as $key => $value) {
            $invalid = new CommandEnvelope($command->id, $command->target, $command->kind, itemRevision: $command->itemRevision,
                engineRevision: $command->engineRevision, arguments: [$key => $value] + $command->arguments);
            $this->reject(fn (): array => $this->app->commands->execute($actor, $invalid), InvalidArgumentException::class);
            self::assertSame($before, $digest->all());
        }
        $joined = $this->app->commands->execute($actor, $command);
        self::assertCount(1, $joined['engine']['data']['seats']);
    }

    public function testThreeViewsDoNotExposeOtherHandsOrMutateStateAndRandomness(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->start();
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $first = $this->app->lobby->views->item(new ItemId('holdem-one'), $this->app->players->access->current($s->first))->engine->data;
        $second = $this->app->lobby->views->item(new ItemId('holdem-one'), $this->app->players->access->current($s->second))->engine->data;
        $public = $this->app->lobby->views->item(new ItemId('holdem-one'), AccessContext::spectator())->engine->data;
        self::assertCount(2, $first['game']['structured']['own_cards']);
        self::assertCount(2, $second['game']['structured']['own_cards']);
        self::assertSame([], array_intersect($first['game']['structured']['own_cards'], $second['game']['structured']['own_cards']));
        self::assertSame([], $public['game']['structured']['own_cards']);
        self::assertSame([], $public['game']['structured']['revealed_hands']);
        self::assertSame($first['game']['structured']['board'], $public['game']['structured']['board']);
        self::assertStringNotContainsString('random', json_encode($public, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('checkpoint', json_encode($public, JSON_THROW_ON_ERROR));
        $this->reject(fn (): mixed => $this->app->lobby->views->item(new ItemId('missing'), AccessContext::spectator()), DomainException::class);
        $this->reject(fn (): mixed => $this->app->players->games->page($s->first, $s->second->player), DomainException::class);
        self::assertSame($before, $digest->all());
    }

    public function testReconnectionRestoresControlAndRevokesCachedPrivateResponses(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->start();
        $disconnect = $s->envelope('holdem-one', $s->first, 'disconnect', commandId: 'old-device-response');
        $this->app->commands->execute($s->first, $disconnect);
        $new = new PlayerContext($s->first->player, 'new-device');
        $public = $this->app->lobby->views->item(new ItemId('holdem-one'), $this->app->players->access->current($new));
        self::assertSame([], $public->engine->data['game']['structured']['own_cards']);
        $restored = $s->act('holdem-one', $new, 'reconnect');
        self::assertCount(2, $restored['engine']['data']['game']['structured']['own_cards']);
        $this->reject(fn (): mixed => $this->app->commands->execute($s->first, $disconnect), DomainException::class);
        $view = $s->act('holdem-one', $new, 'act', ['action' => 'fold', 'arguments' => []]);
        self::assertSame('settling', $view['engine']['data']['status']);
    }

    public function testChangedBodyAndNewKeyWithOldRevisionNeverReplay(): void
    {
        $this->table();
        $s = $this->scenario;
        $command = $s->envelope('holdem-one', $s->first, 'join', ['seat' => 2], 'join-once');
        $this->app->commands->execute($s->first, $command);
        $args = $command->arguments;
        $args['arguments']['seat'] = 3;
        $changed = new CommandEnvelope($command->id, $command->target, $command->kind, itemRevision: $command->itemRevision,
            engineRevision: $command->engineRevision, arguments: $args);
        $stale = new CommandEnvelope(new OperationId('new-key-old-revision'), $command->target, $command->kind,
            itemRevision: $command->itemRevision, engineRevision: $command->engineRevision, arguments: $command->arguments);
        $this->reject(fn (): mixed => $this->app->commands->execute($s->first, $changed), DomainException::class);
        $this->reject(fn (): mixed => $this->app->commands->execute($s->first, $stale), DomainException::class);
        self::assertSame(1800, $s->balance($s->first)->available->units);
    }

    public function testBlockedMemberPreventsStartWithoutChangingExistingHolds(): void
    {
        $this->table();
        $this->ready();
        $s = $this->scenario;
        $this->app->players->profiles->changeStatus($s->second->player, ProfileStatus::Blocked);
        $before = (new DatabaseDigest($this->app->unit->connection()))->all();
        $this->reject(fn (): mixed => $s->act('holdem-one', $s->first, 'start'), DomainException::class);
        self::assertSame($before, (new DatabaseDigest($this->app->unit->connection()))->all());
    }

    public function testBlockedProfileCannotReadPrivateCardsOrReplayAStoredHand(): void
    {
        $this->table();
        $s = $this->scenario;
        $s->start();
        $command = $s->envelope('holdem-one', $s->second, 'disconnect');
        $hand = $this->app->commands->execute($s->second, $command);
        self::assertCount(2, $hand['engine']['data']['game']['structured']['own_cards']);
        $this->app->players->profiles->changeStatus($s->second->player, ProfileStatus::Blocked);
        $actor = $this->app->players->access->current($s->second);
        $view = $this->app->lobby->views->item(new ItemId('holdem-one'), $actor);
        self::assertSame([], $view->engine->data['game']['structured']['own_cards']);
        $this->reject(fn (): array => $this->app->commands->execute($s->second, $command), DomainException::class);
    }
}
