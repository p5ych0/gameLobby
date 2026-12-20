<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use PDO;
use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use P5ych0\GameIntegration\Storage\WorkSchedule;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use PHPUnit\Framework\Attributes\DataProvider;

/** Restore acceptance cases. Use only the standard guarded disposable Compose fixture. */
final class RestoredServiceReadinessTest extends IntegrationTestCase
{
    use RestoreChecks;

    private function verifyRestored(): void
    {
        (new RestoredDatabaseAudit($this->app->unit))->verify();
    }

    public static function overrides(): array
    {
        return ['active claim' => [false], 'retry after failure' => [true]];
    }

    #[DataProvider('overrides')]
    public function testScheduleOverrideMustRemainBounded(bool $retry): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $p = $this->app->players;
        $request = new TransferRequest(new OperationId('timing'), $s->first->player,
            new Amount(new AssetId('CHIP'), 19), $p->provider->id());
        $p->funds->topUp($request, $p->provider);
        $db = $this->app->unit->connection();
        $db->exec("UPDATE player_records SET document=jsonb_set(document::jsonb, '{due_at}', '0')::text
            WHERE kind='outbox' AND id='timing'");
        $schedule = new WorkSchedule($this->app->unit);
        $work = $schedule->claim('transfer');
        self::assertCount(1, $work);
        if ($retry) {
            $schedule->failed($work[0]);
        }
        self::assertSame((int) $retry, $db->query("SELECT failures FROM work_schedule
            WHERE kind='transfer' AND subject='timing'")->fetchColumn());
        $this->acceptRestore($this->verifyRestored(...));
        self::assertSame(1, $db->exec("UPDATE work_schedule SET ready_at=work_time()+86400
            WHERE kind='transfer' AND subject='timing'"));
        $this->rejectRestore($this->verifyRestored(...), 'Restored transfer schedule exceeds its allowed delay.');
    }

    public function testRestoredAllocatorCannotReturnAnExistingSequence(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 100);
        $this->acceptRestore($this->verifyRestored(...));
        $entries = $this->app->players->store->scan(RecordKind::Journal);
        self::assertCount(1, $entries);
        $number = reset($entries)['sequence'];
        self::assertIsInt($number);
        $db = $this->app->unit->connection();
        $db->prepare("SELECT setval('history_sequence', ?, false)")->execute([$number]);
        self::assertSame(['last_value' => $number, 'is_called' => false],
            $db->query('SELECT last_value, is_called FROM history_sequence')->fetch(PDO::FETCH_ASSOC));
        $this->rejectRestore($this->verifyRestored(...), 'Restored history sequence is behind issued numbers.');
    }

    public static function referenceChanges(): array
    {
        return [
            'lost local claim' => ["DELETE FROM player_records
                WHERE kind='unique' AND document::json->>'scope'='provider-reference'"],
            'inconsistent request fingerprint' => ["UPDATE player_records
                SET document=jsonb_set(document::jsonb,'{fingerprint}',to_jsonb(repeat('0',64)))::text
                WHERE kind='unique' AND document::json->>'scope'='provider-reference'"],
            'different reference in receipt' => ["UPDATE player_records
                SET document=jsonb_set(document::jsonb,'{provider_ref}',to_jsonb('other-ref'::text))::text
                WHERE kind='transfer'"],
        ];
    }

    #[DataProvider('referenceChanges')]
    public function testProviderReferenceAgreesWithItsRecordedClaim(string $change): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 100);
        $rows = $this->app->players->store->scan(RecordKind::Transfer);
        self::assertCount(1, $rows);
        self::assertNotNull(reset($rows)['provider_ref']);
        $this->acceptRestore($this->verifyRestored(...));
        self::assertSame(1, $this->app->unit->connection()->exec($change));
        $this->rejectRestore($this->verifyRestored(...), 'Restored provider reference does not match its unique claim.');
    }

    public static function statementChanges(): array
    {
        return [
            'missing line' => ["DELETE FROM player_history WHERE kind='journal'"],
            'wrong pagination key' => ["UPDATE player_history SET sequence_no=sequence_no+1 WHERE kind='journal'"],
            'missing recorded owner changes' => [null],
        ];
    }

    #[DataProvider('statementChanges')]
    public function testStatementCanBeReconciledEvenWhenBalancesMatch(?string $change): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 100);
        $this->acceptRestore($this->verifyRestored(...));
        $history = $this->app->players->balances;
        self::assertCount(1, $history->page($s->first, $s->first->player)->items);
        $db = $this->app->unit->connection();
        if ($change === null) {
            // Keep the key order of the original fingerprint inputs.
            $rows = $this->app->players->store->scan(RecordKind::Journal);
            self::assertCount(1, $rows);
            $row = reset($rows);
            self::assertNotEmpty($row['changes']);
            $row['changes'] = [];
            $update = $db->prepare("UPDATE player_records SET document=? WHERE kind='journal' AND id=?");
            $update->execute([json_encode($row, JSON_THROW_ON_ERROR), array_key_first($rows)]);
            self::assertSame(1, $update->rowCount());
        } else {
            self::assertSame(1, $db->exec($change));
        }
        self::assertSame(200, $s->balance($s->first)->available->units);
        $this->rejectRestore($this->verifyRestored(...), $change === null
            ? 'Journal changes differ from the original posting.'
            : 'Player history differs from its source records.');
    }
}
