<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Storage\RestoredTransferAudit;
use P5ych0\GameIntegration\Storage\WorkSchedule;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\Bucket;
use P5ych0\GamePlayer\Funds\JournalEntry;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Funds\LedgerLine;
use P5ych0\GamePlayer\Funds\MoneyBook;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\Direction;
use P5ych0\GamePlayer\Transfer\TransferResult;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredTransferJournalTest extends IntegrationTestCase
{
    private function withdrawals(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 10);
        $s->player($s->second, 'Bohdan', 10);
        $s->withdraw($s->first, 10, 'withdraw-a');
        $s->withdraw($s->second, 10, 'withdraw-b');
        (new RestoredTransferAudit($this->app->unit))->verify();
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public static function invalidLinks(): array
    {
        $update = 'UPDATE player_records SET ';
        $transfer = " WHERE kind='transfer' AND id='withdraw-a'";
        $schedule = " WHERE kind='transfer' AND subject='withdraw-a'";
        $journal = " WHERE kind='journal' AND document::json #>> '{entry,correlations,operation_id}' = 'withdraw-a'";

        return [
            'owner and projection' => [$update . "player_id='1002', document=replace(document, '1001', '1002')" . $transfer],
            'amount' => [$update . "document=replace(document, '\"units\":20', '\"units\":22')" . $transfer],
            'asset' => [$update . "document=replace(document, 'CHIP', 'COIN')" . $transfer],
            'provider' => [$update . "document=jsonb_set(document::jsonb, '{request,provider_id}', '\"other\"')::text" . $transfer],
            'missing ID' => [$update . "document=jsonb_set(document::jsonb, '{ledger_entries,0}', '\"missing\"')::text" . $transfer],
            'other receipt' => [$update . "document=jsonb_set(document::jsonb, '{ledger_entries}', (SELECT document::jsonb->'ledger_entries'
                FROM player_records WHERE kind='transfer' AND id='withdraw-b'))::text" . $transfer],
            'wrong posting type' => [$update . "document=replace(document, '\"type\":\"withdrawal-hold\"', '\"type\":\"other\"')" . $journal],
            'wrong operation' => [$update . "document=replace(document, 'withdraw-a', 'withdraw-b')" . $journal],
            'zero timestamp' => [$update . "document=jsonb_set(document::jsonb, '{entry,timestamp}', '0')::text" . $journal],
            'missing delta' => [$update . "document=(document::jsonb #- '{entry,lines,0,delta}')::text" . $journal],
            'repeated hold' => [$update . "document=jsonb_set(document::jsonb, '{ledger_entries}', (document::jsonb->'ledger_entries')
                || (document::jsonb->'ledger_entries'))::text" . $transfer],
            'object instead of list' => [$update . "document=jsonb_set(document::jsonb, '{ledger_entries}',
                jsonb_build_object('0', document::jsonb #>> '{ledger_entries,0}'))::text" . $transfer],
            'changed completed credit owner' => [$update . "player_id='1002',
                document=jsonb_set(document::jsonb, '{request,player_id}', '\"1002\"')::text
                WHERE kind='transfer' AND state='succeeded' AND player_id='1001'"],
            'late schedule' => ['UPDATE work_schedule SET ready_at=9223372036854775807' . $schedule],
            'early schedule' => ['UPDATE work_schedule SET ready_at=ready_at-1' . $schedule],
            'invalid lease' => ["UPDATE work_schedule SET lease='broken'" . $schedule],
            'negative retry' => ['UPDATE work_schedule SET failures=-1' . $schedule],
        ];
    }

    #[DataProvider('invalidLinks')]
    public function testTransferMustMatchTheOriginalPostingAndSchedule(string $mutation): void
    {
        $this->withdrawals();
        self::assertSame(1, $this->app->unit->connection()->exec($mutation));
        $this->expectRejection();
    }

    public function testMissingTransferWithItsOutboxAndScheduleCannotHideAnOrphanHold(): void
    {
        $this->withdrawals();
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec("DELETE FROM work_schedule WHERE kind='transfer' AND subject='withdraw-a'"));
        self::assertSame(2, $db->exec("DELETE FROM player_records WHERE kind IN ('transfer','outbox') AND id='withdraw-a'"));
        (new LedgerAudit($this->app->players->store))->verify();
        $this->expectRejection();
    }

    public function testMissingJournalBehindAValidHoldId(): void
    {
        $this->withdrawals();
        $db = $this->app->unit->connection();
        $id = $this->app->players->store->read(RecordKind::Transfer, 'withdraw-a')['ledger_entries'][0];
        $db->prepare("DELETE FROM player_history WHERE kind='journal' AND id=?")->execute([$id]);
        $db->prepare("DELETE FROM player_records WHERE kind='journal' AND id=?")->execute([$id]);
        $this->expectRejection();
    }

    public function testFailedWithdrawalHasOrderedHoldAndReleasePostings(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 10);
        $request = $s->withdraw($s->first, 10, 'withdraw-a');
        $result = new TransferResult($request, Direction::Withdrawal, TransferStatus::Failed);
        $this->app->players->finalizer->confirm($result);
        (new RestoredTransferAudit($this->app->unit))->verify();
        $store = $this->app->players->store;
        $operation = $store->read(RecordKind::Transfer, 'withdraw-a');
        $hash = hash('sha256', 'withdraw-a');
        self::assertSame(['transfer-withdrawal-hold-' . $hash, 'transfer-withdrawal-failed-' . $hash], $operation['ledger_entries']);
        $operation['ledger_entries'] = array_reverse($operation['ledger_entries']);
        $this->app->unit->run(fn (): mixed => $store->replace(RecordKind::Transfer, 'withdraw-a', $operation));
        $this->expectRejection();
    }

    public function testPendingRollbackCannotHideATerminalPosting(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 10);
        $request = $s->withdraw($s->first, 10, 'withdraw-a');
        $players = $this->app->players;
        $pending = $players->store->read(RecordKind::Transfer, 'withdraw-a');
        $work = $players->store->read(RecordKind::Outbox, 'withdraw-a');
        $players->finalizer->confirm(new TransferResult($request, Direction::Withdrawal, TransferStatus::Failed));
        $this->app->unit->run(static function () use ($players, $pending, $work): void {
            $players->store->replace(RecordKind::Transfer, 'withdraw-a', $pending);
            $players->store->replace(RecordKind::Outbox, 'withdraw-a', $work);
        });
        (new LedgerAudit($players->store))->verify();
        $this->expectRejection();
    }

    public function testHostLeaseAndRetryMayTemporarilyOverrideOutboxTiming(): void
    {
        $this->withdrawals();
        $db = $this->app->unit->connection();
        $db->exec("UPDATE player_records SET document=jsonb_set(document::jsonb, '{due_at}', '0')::text WHERE kind='outbox' AND id='withdraw-a'");
        $schedule = new WorkSchedule($this->app->unit);
        $work = $schedule->claim('transfer');
        self::assertSame('withdraw-a', $work[0]['subject']);
        $audit = new RestoredTransferAudit($this->app->unit);
        $audit->verify();
        $schedule->failed($work[0]);
        $audit->verify();
        self::assertSame(1, $db->query("SELECT failures FROM work_schedule WHERE subject='withdraw-a'")->fetchColumn());
    }

    public function testIndependentPostingsNeedNoProviderReceipt(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $store = $this->app->players->store;
        $book = new MoneyBook($store);
        $keys = ['credit' => 'withdrawal-hold', 'transfer-top-up-succeeded-' . hash('sha256', 'award') => 'award'];
        foreach ($keys as $key => $type) {
            $book->post(new JournalEntry(new OperationId($key), new AssetId('CHIP'), $type, 100, [
                new LedgerLine(null, Bucket::Control, -1),
                new LedgerLine($s->first->player, Bucket::Available, 1),
            ]));
        }
        (new RestoredTransferAudit($this->app->unit))->verify();
        (new LedgerAudit($store))->verify();
        self::assertSame(2, $s->balance($s->first)->available->units);
    }

    private function expectRejection(): void
    {
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $audit = new RestoredTransferAudit($this->app->unit);
        $this->reject(fn (): mixed => $audit->verify(), DomainException::class);
        self::assertSame($before, $digest->all());
        self::assertSame(20, $this->scenario->balance($this->scenario->first)->available->units
            + $this->scenario->balance($this->scenario->first)->reservedForWithdrawal->units);
    }
}
