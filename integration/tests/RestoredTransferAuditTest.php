<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\RestoredTransferAudit;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\Direction;
use P5ych0\GamePlayer\Transfer\TransferOutbox;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GamePlayer\Transfer\TransferResult;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredTransferAuditTest extends IntegrationTestCase
{
    private function credit(): TransferRequest
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $players = $this->app->players;
        $request = new TransferRequest(new OperationId('7'), $s->first->player, new Amount(new AssetId('CHIP'), 19), $players->provider->id());
        $players->funds->topUp($request, $players->provider);

        return $request;
    }

    public static function drift(): array
    {
        $change = 'UPDATE player_records SET ';
        $transfer = " WHERE kind = 'transfer'";
        $outbox = " WHERE kind = 'outbox'";
        $profile = " WHERE kind = 'profile'";

        return [
            'miskeyed transfer' => [$change . "id = '8'" . $transfer],
            'wrong request key' => [$change . "document = replace(document, '\"7\"', '\"8\"')" . $transfer],
            'wrong owner' => [$change . "player_id = '1002'" . $transfer],
            'wrong state' => [$change . "state = 'succeeded'" . $transfer],
            'unknown direction' => [$change . "document = replace(document, 'top-up', 'other')" . $transfer],
            'missing amount' => [$change . "document = replace(document, 'amount', 'missing')" . $transfer],
            'zero units' => [$change . "document = replace(document, '19', '0')" . $transfer],
            'wrong direction for postings' => [$change . "document = replace(document, 'top-up', 'withdrawal')" . $transfer],
            'missing ledger entries' => [$change . "document = replace(document, 'ledger_entries', 'missing')" . $transfer],
            'invalid provider reference' => [$change . "document = replace(document, 'null', 'true')" . $transfer],
            'malformed document' => [$change . "document = '{'" . $transfer],
            'missing profile' => ['DELETE FROM player_records' . $profile],
            'wrong profile id' => [$change . "document = replace(document, '1001', '1002')" . $profile],
            'closed owner' => [$change . "document = replace(document, 'active', 'closed')" . $profile],
            'orphan outbox' => ['DELETE FROM player_records' . $transfer],
            'missing outbox' => ['DELETE FROM player_records' . $outbox],
            'miskeyed outbox' => [$change . "id = '8'" . $outbox],
            'wrong outbox id' => [$change . "document = replace(document, '\"7\"', '\"8\"')" . $outbox],
            'completed outbox' => [$change . "document = replace(document, 'false', 'true')" . $outbox],
            'invalid attempts' => [$change . "document = replace(document, '\"attempts\":0', '\"attempts\":-1')" . $outbox],
            'inconsistent lease' => [$change . "document = replace(document, '\"lease_until\":0', '\"lease_until\":1')" . $outbox],
            'missing schedule' => ["DELETE FROM work_schedule WHERE kind = 'transfer'"],
            'orphan schedule' => ["INSERT INTO work_schedule(kind, subject, ready_at) VALUES ('transfer', '8', 100)"],
        ];
    }

    #[DataProvider('drift')]
    public function testRestoredDataMustPassBeforeWorkersCanResume(string $mutation): void
    {
        $this->credit();
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec($mutation));
        $digest = new DatabaseDigest($db);
        $before = $digest->all();
        $other = new PgUnit((new Connection())->open());
        $audit = new RestoredTransferAudit($other);
        $this->reject(fn (): mixed => $audit->verify(), DomainException::class);
        self::assertFalse($other->connection()->inTransaction());
        self::assertSame($before, $digest->all());
    }

    public function testValidLeasesAndTerminalTransferArePreservedAcrossAudit(): void
    {
        $request = $this->credit();
        $players = $this->app->players;
        $audit = new RestoredTransferAudit($this->app->unit);
        $players->profiles->changeStatus($request->player, ProfileStatus::Blocked);
        $audit->verify();
        $outbox = new TransferOutbox($players->store, $this->app->clock);
        $lease = $outbox->claim($request->id);
        self::assertNotNull($lease);
        $audit->verify();
        $players->finalizer->confirm(new TransferResult($request, Direction::TopUp, TransferStatus::Failed));
        $players->profiles->changeStatus($request->player, ProfileStatus::Closed);
        $audit->verify();
        $outbox->release($lease);
        $audit->verify();
        self::assertTrue($players->store->read(RecordKind::Outbox, '7')['complete']);
        self::assertSame([], $players->store->scan(RecordKind::Journal));
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec("UPDATE player_records SET document = replace(document, 'true', 'false') WHERE kind='outbox'"));
        $this->reject(fn (): mixed => $audit->verify(), DomainException::class);
    }

    public function testRestoredAuditDoesNotAdoptAnExistingTransaction(): void
    {
        $this->credit();
        $this->app->unit->run(function (): void {
            $audit = new RestoredTransferAudit($this->app->unit);
            $this->reject(fn (): mixed => $audit->verify(), DomainException::class);
            self::assertTrue($this->app->unit->connection()->inTransaction());
        });
    }

    public function testWrongAccountMetadataCannotHideAPositiveBalanceFromClosure(): void
    {
        $this->changeAccountOwner();
        $players = $this->app->players;
        $owner = $this->scenario->first->player;
        $this->reject(fn (): mixed => $players->profiles->changeStatus($owner, ProfileStatus::Closed), DomainException::class);
        self::assertSame(ProfileStatus::Active, $players->profiles->get($owner)->status);
        self::assertCount(1, $players->store->accountsOf($owner));
        self::assertSame([], $players->store->accountsOf($this->scenario->second->player));
    }

    public function testWrongAccountMetadataAlsoFailsTheOfflineCheck(): void
    {
        $this->changeAccountOwner();
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $audit = new RestoredTransferAudit($this->app->unit);
        $this->reject(fn (): mixed => $audit->verify(), DomainException::class);
        self::assertSame($before, $digest->all());
    }

    private function changeAccountOwner(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 10);
        $s->player($s->second, 'Bohdan', 0);
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec("UPDATE player_records SET player_id = '1002' WHERE kind='account' AND player_id='1001'"));
        self::assertSame(20, $s->balance($s->first)->available->units);
    }
}
