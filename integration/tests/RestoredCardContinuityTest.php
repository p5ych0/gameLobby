<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\CardGames\Table\HouseAccount;
use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use P5ych0\GameIntegration\Storage\WorkSchedule;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Storage\RecordKind;
use PHPUnit\Framework\Attributes\DataProvider;

/** Continuity tests. Run only with the integration suite's disposable Compose fixture. */
final class RestoredCardContinuityTest extends IntegrationTestCase
{
    use RestoreChecks;

    private function checkValidState(): void
    {
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
    }

    private function checkRejectedState(string $reason): void
    {
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->rejectRestore($audit->verify(...), $reason);
    }

    private function changeOne(string $sql): void
    {
        self::assertSame(1, $this->app->unit->connection()->exec($sql));
    }

    public function testPayoutIsFoundByTheScheduleAndPaidOnce(): void
    {
        $this->table();
        $match = $this->finish();
        $this->checkValidState();
        $queue = new WorkSchedule($this->app->unit);
        $jobs = $queue->claim('settlement');
        self::assertCount(1, $jobs);
        self::assertSame($match, $jobs[0]['subject']);
        self::assertTrue($queue->start($jobs[0]));
        $this->checkValidState();
        self::assertTrue($this->app->settlements->run($jobs[0]['subject'])['complete']);
        self::assertSame([], $this->app->cards->runtime->jobs->pending());
        self::assertSame([], $queue->claim('settlement'));
        $this->checkValidState();
        $digest = new DatabaseDigest($this->app->unit->connection());
        $paid = $digest->all();
        self::assertTrue($this->app->settlements->run($match)['complete']);
        self::assertSame($paid, $digest->all());
        $this->checkValidState();
    }

    public static function payoutCases(): array
    {
        return [
            'missing queue entry' => [
                "DELETE FROM work_schedule WHERE kind = 'settlement'",
                'Missing or unexpected settlement schedule.',
            ],
            'missing durable job' => [
                'DELETE FROM settlement_jobs WHERE NOT complete',
                'Missing or unexpected settlement job.',
            ],
            'premature completion' => [
                'UPDATE settlement_jobs SET complete = true WHERE NOT complete',
                'Settlement completion differs from the table.',
            ],
            'wrong plan fingerprint' => [
                "UPDATE settlement_jobs SET fingerprint = 'different' WHERE NOT complete",
                'Settlement job differs from the table plan.',
            ],
        ];
    }

    #[DataProvider('payoutCases')]
    public function testPendingPayoutRemainsDispatchable(string $sql, string $reason): void
    {
        $this->table();
        $match = $this->finish();
        self::assertSame([$match], $this->app->cards->runtime->jobs->pending());
        $this->checkValidState();
        $this->changeOne($sql);
        $this->checkRejectedState($reason);
    }

    public static function sessionCases(): array
    {
        return [
            'missing current session' => ['DELETE FROM game_sessions'],
            'wrong checkpoint revision' => ['UPDATE game_sessions SET revision = revision + 1'],
            'wrong session pointer' => ['UPDATE game_tables SET session_id = NULL'],
        ];
    }

    #[DataProvider('sessionCases')]
    public function testCurrentSessionCanBeRead(string $sql): void
    {
        $this->table();
        $this->scenario->start();
        $store = $this->app->cards->runtime->store;
        $read = static fn (): mixed => $store->find('table-holdem-one');
        self::assertSame('running', $read()->status()->value);
        $this->checkValidState();
        $this->changeOne($sql);
        $this->reject($read, DomainException::class);
        $this->checkRejectedState('Current table session or checkpoint is inconsistent.');
    }

    public function testOccupiedWaitingTableNeedsMaintenance(): void
    {
        $this->table();
        $this->ready();
        $this->checkValidState();
        $this->changeOne("DELETE FROM work_schedule WHERE kind = 'maintenance'");
        $this->checkRejectedState('Missing or unexpected table maintenance work.');
    }

    public function testMissingTableCannotOwnMaintenanceWork(): void
    {
        $this->table();
        $this->checkValidState();
        $this->changeOne("INSERT INTO work_schedule(kind, subject, ready_at) VALUES ('maintenance', 'absent', 0)");
        $this->checkRejectedState('Missing or unexpected table maintenance work.');
    }

    public static function metadataCases(): array
    {
        return [
            'other owner' => ["UPDATE game_tables SET owner_id = '1002' WHERE owner_id = '1001'"],
            'wrong revision' => ['UPDATE game_tables SET revision = revision + 1'],
            'wrong status' => ["UPDATE game_tables SET status = 'closed' WHERE status = 'waiting'"],
        ];
    }

    #[DataProvider('metadataCases')]
    public function testWaitingTableMetadata(string $sql): void
    {
        $this->table();
        $this->checkValidState();
        $this->changeOne($sql);
        $this->checkRejectedState('Restored table metadata differs from its document.');
    }

    public function testBlackjackBankIsBoundBeforePlay(): void
    {
        $s = $this->scenario;
        $s->seed();
        $bank = new PlayerContext(new PlayerId(HouseAccount::forOwner($s->first->player->value)), 'treasury');
        $s->player($bank, 'House bank', 1000);
        $s->add('bj', profile: 'blackjack', fields: ['hands' => 1, 'bankChips' => 500]);
        $s->open();
        $this->checkValidState();
        $this->changeOne('UPDATE game_tables SET bank_id = NULL WHERE bank_id IS NOT NULL');
        $this->checkRejectedState('Restored table metadata differs from its document.');
    }

    public function testSettledPlayerCannotLoseBothHistoryRecords(): void
    {
        $this->table();
        $this->app->settlements->run($this->finish());
        $this->checkValidState();
        $this->changeOne("DELETE FROM player_history WHERE kind = 'game' AND player_id = '1001'");
        $this->changeOne("DELETE FROM player_records WHERE kind = 'game' AND player_id = '1001'");
        $this->checkRejectedState('Settled card participation has no matching game history.');
    }

    public function testCompletedCardGameMustKeepItsActualStatus(): void
    {
        $this->table();
        $this->app->settlements->run($this->finish());
        $this->checkValidState();
        $store = $this->app->players->store;
        $games = $store->scan(RecordKind::Game);
        self::assertCount(2, $games);
        $key = array_key_first($games);
        $record = $games[$key];
        self::assertSame('completed', $record['finish']['status']);
        self::assertNotSame('cancelled', $record['finish']['outcome']);
        $record['finish']['status'] = 'cancelled';
        $this->app->unit->run(fn (): mixed => $store->replace(RecordKind::Game, $key, $record));
        $this->checkRejectedState('Card game status differs from its outcome.');
    }
}
