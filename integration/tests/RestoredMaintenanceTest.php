<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Command\TableMaintenance;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgCatalogStore;
use P5ych0\GameIntegration\Storage\RestoredMaintenanceAudit;
use P5ych0\GameIntegration\Storage\RestoredSettlementAudit;
use P5ych0\GameIntegration\Storage\WorkSchedule;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GameLobby\Storage\CatalogRepository;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredMaintenanceTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string INVALID = 'Invalid restored table maintenance schedule.';
    private const string MISSING = 'Missing or unexpected table maintenance work.';

    public static function invalidRows(): array
    {
        return [
            'missing timeout' => ['deadline = NULL'],
            'shifted timeout' => ['deadline = deadline + 1'],
            'delayed safety check' => ['ready_at = work_time() + 3700'],
            'invalid time' => ['ready_at = -1'],
            'invalid failure count' => ['failures = -1'],
            'invalid token' => ["lease = 'invalid'"],
            'delayed lease' => ["lease = repeat('a', 32), ready_at = work_time() + 40"],
            'delayed retry' => ['failures = 2, ready_at = work_time() + 20'],
        ];
    }

    #[DataProvider('invalidRows')]
    public function testWaitingDeadlineAndDispatchAreCheckedSeparately(string $set): void
    {
        $this->table();
        $this->ready();
        $audit = new RestoredMaintenanceAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec("UPDATE work_schedule SET $set WHERE kind = 'maintenance'"));
        $this->rejectRestore($audit->verify(...), self::INVALID);
    }

    public static function invalidDocuments(): array
    {
        return [
            'missing seats' => ["document = (document::jsonb - 'seats')::text"],
            'invalid waiting seat' => ["document = jsonb_set(document::jsonb, '{seats,0,number}', '0')::text"],
        ];
    }

    #[DataProvider('invalidDocuments')]
    public function testUnreadableSeatDataCannotHideTheRequiredWake(string $set): void
    {
        $this->table();
        $this->ready();
        $audit = new RestoredMaintenanceAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec("UPDATE game_tables SET $set"));
        $this->rejectRestore($audit->verify(...), self::INVALID);
    }

    public function testExpiredHoldIsDiscoveredAndReturnedExactlyOnceOnAFreshConnection(): void
    {
        $old = new Application($this->app->unit->connection(), new Clock(time() - 7200));
        $this->scenario = new Scenario($old);
        $this->table();
        $s = $this->scenario;
        $s->act('holdem-one', $s->first, 'join', ['seat' => 2]);
        self::assertSame(1200, $s->balance($s->first)->reservedForPlay->units);
        $this->app = new Application((new Connection())->open());
        $audit = new RestoredMaintenanceAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $schedule = new WorkSchedule($this->app->unit);
        [$work] = $schedule->claim('maintenance');
        self::assertTrue($schedule->start($work));
        $this->acceptRestore($audit->verify(...));
        $maintenance = $this->maintenance($this->app);
        $item = new ItemId($schedule->item($work['subject']));
        $maintenance->expire($item);
        $maintenance->expire($item);
        $schedule->checked($work, time());
        $this->acceptRestore($audit->verify(...));
        self::assertSame([], $schedule->claim('maintenance'));
        self::assertSame([], $this->app->cards->runtime->store->find('table-holdem-one')->seats());
        self::assertSame(['expired'], array_column($this->app->players->store->scan(RecordKind::Reserve), 'state'));
        self::assertSame(0, $s->balance($s->first)->reservedForPlay->units);
        self::assertSame(3000, $s->balance($s->first)->available->units);
    }

    public function testEarlyWakeRetryAndNewerWakeAreEligibleBeforeTheDeadline(): void
    {
        $this->table();
        $this->ready();
        $unit = $this->app->unit;
        $audit = new RestoredMaintenanceAudit($unit);
        $queue = new WorkSchedule($unit);
        $profiles = $this->app->players->profiles;
        $player = $this->scenario->second->player;
        $profiles->changeStatus($player, ProfileStatus::Blocked);
        $this->acceptRestore($audit->verify(...));
        [$work] = $queue->claim('maintenance');
        $queue->failed($work);
        $this->acceptRestore($audit->verify(...));
        $profiles->changeStatus($player, ProfileStatus::Active);
        $this->acceptRestore($audit->verify(...));
        [$retry] = $queue->claim('maintenance');
        $this->acceptRestore($audit->verify(...));
        $queue->checked($retry, time());
        $this->acceptRestore($audit->verify(...));
        self::assertTrue($unit->connection()->query('SELECT ready_at BETWEEN work_time() + 1700 AND work_time() + 3600
            FROM work_schedule')->fetchColumn());
    }

    public function testGrantDeadlineBoundsTheNextOrdinaryCheck(): void
    {
        $this->table();
        $this->ready();
        $db = $this->app->unit->connection();
        $db->exec("INSERT INTO room_grants(room_id, recipient, expires_at) VALUES ('mixed', '1002', work_time() + 60)");
        $db->exec('UPDATE work_schedule SET ready_at = work_time()');
        $schedule = new WorkSchedule($this->app->unit);
        [$work] = $schedule->claim('maintenance');
        $schedule->checked($work, time());
        $audit = new RestoredMaintenanceAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $db->exec('UPDATE work_schedule SET ready_at = work_time() + 120');
        $this->rejectRestore($audit->verify(...), self::INVALID);
    }

    public function testWaitingWorkerRequiresAReadableCatalogueItem(): void
    {
        $this->table();
        $this->ready();
        $audit = new RestoredMaintenanceAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec("UPDATE catalog_records SET document =
            jsonb_set(document::jsonb, '{accepting}', 'null')::text WHERE kind = 'item'"));
        $this->rejectRestore($audit->verify(...), 'Invalid restored card table placement.');
    }

    public static function activeStates(): array
    {
        return [['running'], ['paused']];
    }

    #[DataProvider('activeStates')]
    public function testAnActiveMatchKeepsItsMaintenanceUntilSettlement(string $state): void
    {
        $this->table();
        $s = $this->scenario;
        $s->start();
        $unit = $this->app->unit;
        $audit = new RestoredMaintenanceAudit($unit);
        $this->acceptRestore($audit->verify(...));
        $s->act('holdem-one', $s->first, 'disconnect');
        $db = $unit->connection();
        self::assertSame(2000000120, $db->query('SELECT deadline FROM work_schedule')->fetchColumn());
        if ($state === 'paused') {
            $this->maintenance(new Application($db, new Clock(2000000121)))->expire(new ItemId('holdem-one'));
            self::assertNull($db->query('SELECT deadline FROM work_schedule')->fetchColumn());
        }
        self::assertSame($state, $db->query('SELECT status FROM game_tables')->fetchColumn());
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $db->exec("DELETE FROM work_schedule WHERE kind = 'maintenance'"));
        $this->rejectRestore($audit->verify(...), self::MISSING);
    }

    public static function inactiveStates(): array
    {
        return [['empty'], ['settling'], ['paid']];
    }

    #[DataProvider('inactiveStates')]
    public function testNoExtraWakeAfterSeatsAreReleasedOrThePayoutIsScheduled(string $state): void
    {
        $this->table();
        if ($state !== 'empty') {
            $match = $this->finish();
            if ($state === 'paid') {
                $this->app->settlements->run($match);
            }
        }
        $audit = new RestoredMaintenanceAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec("INSERT INTO work_schedule(kind, subject, ready_at)
            VALUES ('maintenance', 'table-holdem-one', 0)"));
        $this->rejectRestore($audit->verify(...), self::MISSING);
    }

    public function testNeitherAuditMayTakeOverTheCallersWriteTransaction(): void
    {
        $unit = $this->app->unit;
        $unit->run(function () use ($unit): void {
            foreach ([new RestoredMaintenanceAudit($unit), new RestoredSettlementAudit($unit)] as $audit) {
                $this->reject($audit->verify(...), DomainException::class);
                self::assertTrue($unit->writing());
                self::assertTrue($unit->connection()->inTransaction());
            }
        });
    }

    private function maintenance(Application $app): TableMaintenance
    {
        return new TableMaintenance($app->cards->runtime, new CatalogRepository(new PgCatalogStore($app->unit)));
    }
}
