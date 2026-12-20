<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GameIntegration\Storage\RestoredSettlementAudit;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\PublicPreferansDriver;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Storage\RecordKind;

final class FriendsTest extends IntegrationTestCase
{
    use RestoreChecks;

    public function testCompletePrivatePreferansMatchHasHistoryButNoFinancialMovement(): void
    {
        [$players, $match, $before] = $this->pendingMatch();
        $audit = new RestoredSettlementAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $this->app->settlements->run($match);
        $this->acceptRestore($audit->verify(...));
        self::assertSame($before, $this->app->players->store->scan(RecordKind::Journal));
        self::assertSame([], $this->app->players->store->scan(RecordKind::Reserve));
        foreach ($players as $actor) {
            $history = $this->app->players->games->page($actor, $actor->player)->items;
            self::assertCount(1, $history);
            self::assertSame('completed', $history[0]['type']);
            self::assertNull($history[0]['buy_in']);
            self::assertNotEmpty($history[0]['scores']);
        }
    }

    public function testLosingBothPersonalRecordsBlocksEvenASettlementWithoutStakes(): void
    {
        $this->pendingMatch();
        $audit = new RestoredSettlementAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec("DELETE FROM player_history WHERE kind = 'game' AND player_id = '1001'"));
        self::assertSame(1, $db->exec("DELETE FROM player_records WHERE kind = 'game' AND player_id = '1001'"));
        $this->rejectRestore($audit->verify(...), 'Current card game differs from its table or placement.');
    }

    private function pendingMatch(): array
    {
        $s = $this->scenario;
        $s->seed();
        $s->room('friends');
        $s->add('preferans', profile: 'preferans-sochi', fields: ['hands' => 1], roomId: 'friends');
        $third = new PlayerContext(new PlayerId('1003'), 'device-three');
        $s->player($third, 'Claire', 0);
        $this->invite('second', $s->second);
        $this->invite('third', $third);
        $s->open('friends');
        $players = [$s->first, $s->second, $third];
        $before = $this->app->players->store->scan(RecordKind::Journal);
        foreach ($players as $index => $actor) {
            $s->act('preferans', $actor, 'join', ['seat' => $index + 1]);
        }
        foreach ($players as $actor) {
            $s->act('preferans', $actor, 'ready');
        }
        $s->act('preferans', $s->first, 'start');
        $match = (new PublicPreferansDriver($s, $players))->finish('preferans');

        return [$players, $match, $before];
    }

    public function testRevokedInvitationBlocksEvenAnExactCachedCommandResponse(): void
    {
        $s = $this->scenario;
        $s->seed();
        $s->room('friends');
        $s->add('preferans', profile: 'preferans-sochi', fields: ['hands' => 1], roomId: 'friends');
        $actor = $this->app->players->access->current($s->second);
        $this->reject(fn (): mixed => $this->app->lobby->views->item(new ItemId('preferans'), $actor), DomainException::class);
        $this->invite('second', $s->second);
        $s->open('friends');
        $join = $s->envelope('preferans', $s->second, 'join', ['seat' => 2], 'private-join');
        $this->app->commands->execute($s->second, $join);
        $room = $this->app->lobby->views->room(new RoomId('friends'), $this->app->players->access->current($s->first));
        $this->app->commands->execute($s->first, new CommandEnvelope(new OperationId('revoke-second'), 'friends', CommandKind::Revoke,
            roomRevision: $room->revision, arguments: ['id' => 'second']));
        $this->reject(fn (): mixed => $this->app->commands->execute($s->second, $join), DomainException::class);
        self::assertCount(1, $this->app->lobby->views->rooms($actor));
    }

    private function invite(string $id, PlayerContext $guest): void
    {
        $s = $this->scenario;
        $room = $this->app->lobby->views->room(new RoomId('friends'), $this->app->players->access->current($s->first));
        $this->app->commands->execute($s->first, new CommandEnvelope(new OperationId('invite-'.$id), 'friends', CommandKind::Invite,
            roomRevision: $room->revision, arguments: ['id' => $id, 'playerId' => $guest->player->value, 'expiresAt' => 2000001000]));
    }
}
