<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\CardGames\Table\HouseAccount;
use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredReserveTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string BINDING = 'Reservation match binding or settlement state differs.';
    private const string INVALID = 'Invalid restored reservation or owner.';
    private const string INDEX = 'Invalid restored reservation index.';
    private const string POSTING = 'Reservation differs from its journal movements.';
    private const string SETTLEMENT = 'Restored settlement differs from its payouts or postings.';

    public static function activeDamage(): array
    {
        return [
            'missing seat and role claims' => ["DELETE FROM player_records WHERE kind = 'reserve_index'", self::INDEX],
            'different key' => ["UPDATE player_records SET id = 'wrong' || id WHERE kind = 'reserve_index'", self::INDEX],
            'orphan index' => ["DELETE FROM player_records WHERE kind = 'reserve'", self::INVALID],
            'incorrect state' => ["UPDATE player_records SET state = 'released' WHERE kind = 'reserve'", self::INVALID],
            'wrong owner' => ["UPDATE player_records SET player_id = '9999' WHERE kind = 'reserve' AND player_id = '1001'", self::INVALID],
            'invalid request' => ["UPDATE player_records SET document = '{}' WHERE kind = 'reserve'", self::INVALID],
            'wrong amount' => ["UPDATE player_records SET document =
                jsonb_set(document::jsonb, '{request,amount,units}', '1')::text WHERE kind = 'reserve'", self::POSTING],
            'empty receipt' => ["UPDATE player_records SET document =
                jsonb_set(document::jsonb, '{ledger_entries}', '[]')::text WHERE kind = 'reserve'", self::POSTING],
            'wrong match' => ["UPDATE player_records SET match_id = 'other', document =
                jsonb_set(document::jsonb, '{match_id}', '\"other\"')::text WHERE kind = 'reserve'", self::BINDING],
            'missing seat' => ["DELETE FROM table_seats", 'Table funding differs from its open reservations.'],
            'missing both histories' => ["DELETE FROM player_history WHERE kind = 'game'; DELETE FROM player_records WHERE kind = 'game'",
                'Table funding differs from its open reservations.'],
            'orphan balance' => ["DELETE FROM player_records WHERE kind IN ('reserve', 'reserve_index')",
                'Reserved play balance differs from open reservations.'],
        ];
    }

    #[DataProvider('activeDamage')]
    public function testActiveHoldLinks(string $sql, string $error): void
    {
        $this->table();
        $this->scenario->start();
        $this->damage($sql, $error);
    }

    public static function settlementDamage(): array
    {
        return [
            'missing settlement' => ["DELETE FROM player_records WHERE kind = 'settlement'", self::BINDING],
            'broken settlement' => ["UPDATE player_records SET document = '{}' WHERE kind = 'settlement'"],
            'wrong key' => ["UPDATE player_records SET id = 'different' WHERE kind = 'settlement'", self::BINDING],
            'wrong fingerprint' => ["UPDATE player_records SET document =
                jsonb_set(document::jsonb, '{fingerprint}', '\"different\"')::text WHERE kind = 'settlement'"],
            'wrong payment' => ["UPDATE player_records SET document =
                jsonb_set(document::jsonb, '{ledger_entries,1}', '\"different\"')::text WHERE kind = 'reserve'"],
            'missing journal link' => ["UPDATE player_records SET document =
                jsonb_set(document::jsonb, '{ledger_entries,CHIP}', 'null')::text WHERE kind = 'settlement'"],
        ];
    }

    #[DataProvider('settlementDamage')]
    public function testSettledHoldLinksAfterAReplay(string $sql, string $error = self::SETTLEMENT): void
    {
        $this->table();
        $match = $this->finish();
        $this->app->settlements->run($match);
        $this->app->settlements->run($match);
        $this->damage($sql, $error);
    }

    public function testClosedClaimsCanPassToTheNextHold(): void
    {
        $this->table();
        $this->ready();
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'unready');
        $this->acceptRestore($audit->verify(...));
        $s->act('holdem-one', $s->first, 'ready');
        $this->acceptRestore($audit->verify(...));
    }

    public function testHeldFundsCanBeReleasedForABlockedOwnerButNotAClosedOne(): void
    {
        $this->table();
        $this->ready();
        $sql = "UPDATE player_records SET document = jsonb_set(document::jsonb, '{status}', '\"%s\"')::text
            WHERE kind = 'profile' AND id = '1001'";
        self::assertSame(1, $this->app->unit->connection()->exec(sprintf($sql, 'blocked')));
        $this->damage(sprintf($sql, 'closed'), self::INVALID);
    }

    public function testChangedExpiryWouldBlockTheNextActivation(): void
    {
        $this->table();
        $this->ready();
        $this->damage("UPDATE player_records SET document = jsonb_set(document::jsonb, '{request,expires_at}',
            '2100000000')::text WHERE kind = 'reserve'", 'Table funding differs from its open reservations.');
    }

    public function testHouseHasAnActiveReservationWithoutPersonalGameHistory(): void
    {
        $s = $this->scenario;
        $s->seed();
        $bank = new PlayerContext(new PlayerId(HouseAccount::forOwner($s->first->player->value)), 'treasury');
        $s->player($bank, 'House bank', 1000);
        $s->add('bj', profile: 'blackjack', fields: ['hands' => 1, 'bankChips' => 500]);
        $s->open();
        $s->act('bj', $s->first, 'join', ['seat' => 1]);
        $s->act('bj', $s->first, 'ready');
        $s->act('bj', $s->first, 'start');
        $this->damage("UPDATE player_records SET match_id = 'other', document =
            jsonb_set(document::jsonb, '{match_id}', '\"other\"')::text WHERE kind = 'reserve' AND seat_id = 'house'", self::BINDING);
    }

    private function damage(string $sql, string $error): void
    {
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertGreaterThan(0, $this->app->unit->connection()->exec($sql));
        $this->rejectRestore($audit->verify(...), $error);
    }
}
