<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use JsonException;
use OutOfBoundsException;
use P5ych0\GameIntegration\Storage\RestoredCatalogAudit;
use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredOwnerTest extends IntegrationTestCase
{
    use RestoreChecks;

    private function valid(): void
    {
        $this->acceptRestore((new RestoredDatabaseAudit($this->app->unit))->verify(...));
    }

    private function pendingWithoutOwnerAtTable(): string
    {
        $this->table(0);
        $s = $this->scenario;
        $left = new PlayerContext(new PlayerId('1003'), 'left');
        $right = new PlayerContext(new PlayerId('1004'), 'right');
        $s->player($left, 'Claire', 1500);
        $s->player($right, 'Daniel', 1500);
        $s->act('holdem-one', $left, 'join', ['seat' => 2]);
        $s->act('holdem-one', $right, 'join', ['seat' => 5]);
        $s->act('holdem-one', $left, 'ready');
        $s->act('holdem-one', $right, 'ready');
        $s->act('holdem-one', $s->first, 'start');
        $end = $s->act('holdem-one', $left, 'act', ['action' => 'fold', 'arguments' => []]);

        return $end['engine']['data']['match_id'];
    }

    public static function statuses(): array
    {
        return [[ProfileStatus::Active], [ProfileStatus::Blocked]];
    }

    #[DataProvider('statuses')]
    public function testPayoutWithUnseatedOwner(ProfileStatus $status): void
    {
        $id = $this->pendingWithoutOwnerAtTable();
        $owner = $this->scenario->first->player;
        $this->app->players->access->assign($owner, ['managedRooms' => ['mixed']]);
        $this->app->players->profiles->changeStatus($owner, $status);
        $this->valid();
        $db = $this->app->unit->connection();
        self::assertSame(0, $db->query("SELECT count(*) FROM player_history WHERE player_id = '1001'")->fetchColumn());
        self::assertTrue($this->app->settlements->run($id)['complete']);
        self::assertSame(1, $db->query("SELECT count(*) FROM player_records WHERE kind = 'journal'
            AND document::json->'entry'->>'type' = 'settlement'")->fetchColumn());
        self::assertSame([], $this->app->cards->runtime->jobs->pending());
        $digest = new DatabaseDigest($db);
        $before = $digest->all();
        self::assertTrue($this->app->settlements->run($id)['complete']);
        self::assertSame($before, $digest->all());
        $this->valid();
    }

    public function testOwnerMayCloseAfterTheRoomAndPayoutRetire(): void
    {
        $id = $this->pendingWithoutOwnerAtTable();
        $owner = $this->scenario->first;
        $profiles = $this->app->players->profiles;
        $close = fn (): mixed => $profiles->changeStatus($owner->player, ProfileStatus::Closed);
        $this->reject($close, DomainException::class);
        $actor = $this->app->players->access->current($owner);
        $room = new RoomId('mixed');
        $lobby = $this->app->lobby;
        $lobby->rooms->close($room, $lobby->views->room($room, $actor)->revision, $actor);
        $this->reject($close, DomainException::class);
        $this->valid();
        self::assertTrue($this->app->settlements->run($id)['complete']);
        $close();
        self::assertSame(ProfileStatus::Closed, $profiles->get($owner->player)->status);
        $this->valid();
    }

    public static function corruptions(): array
    {
        $missing = 'Missing or inconsistent card table owner.';
        $invalid = 'Unreadable card table owner.';
        $claims = 'Unreadable card table owner claims.';
        $where = " WHERE kind = 'profile' AND id = '1001'";
        $update = 'UPDATE player_records SET document = ';

        return [
            'lost' => ['DELETE FROM player_records' . $where, $missing, OutOfBoundsException::class],
            'wrong key' => ["UPDATE player_records SET id = '9911'" . $where, $missing],
            'identity' => [$update . "replace(document,'1001','1002')" . $where, $missing],
            'bad JSON' => ["WITH lost AS (DELETE FROM player_records" . $where . " RETURNING kind, id)
                INSERT INTO player_records (kind, id, document) SELECT kind, id, '{' FROM lost", $missing, JsonException::class],
            'closed with pending guests' => [$update . "replace(document,'active','closed')" . $where,
                'Closed profile owns a live card table or room.'],
            'missing field' => [$update . "(document::jsonb - 'status')::text" . $where, $missing],
            'invalid name' => [$update . "replace(document,'Ada',' ')" . $where, $invalid],
            'status' => [$update . "replace(document,'active','missing')" . $where, $invalid],
            'wrong type' => [$update . "jsonb_set(document::jsonb,'{display_name}','5')::text" . $where, $invalid],
            'broken claims' => ["INSERT INTO host_claims VALUES ('1001','bad')", $claims, JsonException::class],
            'scalar claims' => ["INSERT INTO host_claims VALUES ('1001','false')", $claims],
        ];
    }

    #[DataProvider('corruptions')]
    public function testOwnerReadRequiredBeforePayout(string $sql, string $reason, ?string $failure = null): void
    {
        $id = $this->pendingWithoutOwnerAtTable();
        $this->valid();
        $unit = $this->app->unit;
        $db = $unit->connection();
        self::assertSame(1, $db->exec($sql));
        $this->rejectRestore((new RestoredCatalogAudit($unit))->verify(...), $reason);
        $this->rejectRestore((new RestoredDatabaseAudit($unit))->verify(...), $reason);
        if ($failure !== null) {
            $before = (new DatabaseDigest($db))->all();
            $sequence = $this->allocatorState($db);
            $this->reject(fn (): array => $this->app->settlements->run($id), $failure);
            self::assertFalse($unit->active());
            self::assertFalse($db->inTransaction());
            self::assertSame($before, (new DatabaseDigest($db))->all());
            self::assertSame([$id], $this->app->cards->runtime->jobs->pending());
            // Unlike the read-only audit, a rolled back posting consumes a sequence value.
            self::assertGreaterThan($sequence['last_value'], $this->allocatorState($db)['last_value']);
            $this->rejectRestore((new RestoredDatabaseAudit($unit))->verify(...), $reason);
        }
    }
}
