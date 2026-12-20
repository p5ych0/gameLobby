<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Storage\RestoredReferenceAudit;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\Direction;
use P5ych0\GamePlayer\Transfer\PlayerFundsService;
use P5ych0\GamePlayer\Transfer\ProviderRegistry;
use P5ych0\GamePlayer\Transfer\TopUpProvider;
use P5ych0\GamePlayer\Transfer\TransferFinalizer;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GamePlayer\Transfer\TransferResult;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use P5ych0\GamePlayer\Transfer\VerifiedProviderEvent;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredReferenceTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string MISMATCH = 'Restored provider reference does not match its unique claim.';
    private const string ORPHAN = 'Restored provider reference claim has no matching transfer.';

    public static function damage(): array
    {
        $transfer = "UPDATE player_records SET document=jsonb_set(document::jsonb, ";
        $where = ")::text WHERE kind='transfer'";
        $claim = " WHERE kind='unique'";

        return [
            'wrong scope' => ["UPDATE player_records SET document=replace(document,'provider-reference','provider-event')" . $claim, self::MISMATCH],
            'wrong key' => ["UPDATE player_records SET id=repeat('a',64)" . $claim, self::MISMATCH],
            'invalid claim' => ["UPDATE player_records SET document='{'" . $claim, self::MISMATCH],
            'missing scope' => ["INSERT INTO player_records(kind,id,document) VALUES ('unique',repeat('c',64),'{}')", self::MISMATCH],
            'invalid depth' => ["UPDATE player_records SET document=(document::jsonb ||
                jsonb_build_object('extra',(repeat('[',65) || '1' || repeat(']',65))::jsonb))::text" . $claim, self::MISMATCH],
            'duplicate scope' => ["UPDATE player_records SET document='{\"scope\":\"provider-event\",' || substr(document,2)" . $claim, self::MISMATCH],
            'wrong direction' => [$transfer . "'{direction}', '\"withdrawal\"'" . $where, self::MISMATCH],
            'unknown direction' => [$transfer . "'{direction}', '\"invalid\"'" . $where, self::MISMATCH],
            'unrelated transfer key' => [$transfer . "'{request,operation_id}', '\"other\"'" . $where, self::MISMATCH],
            'numeric reference' => [$transfer . "'{provider_ref}', '0'" . $where, self::MISMATCH],
            'empty reference' => [$transfer . "'{provider_ref}', '\"\"'" . $where, self::MISMATCH],
            'wrong amount' => [$transfer . "'{request,amount,units}', '21'" . $where, self::MISMATCH],
            'another provider' => [$transfer . "'{request,provider_id}', '\"unrelated\"'" . $where, self::MISMATCH],
            'erased reference' => [$transfer . "'{provider_ref}', 'null'" . $where, self::ORPHAN],
            'extra claim' => ["INSERT INTO player_records(kind,id,document) SELECT kind, repeat('b',64), document FROM player_records" . $claim, self::ORPHAN],
            'lost transfer' => ["DELETE FROM player_records WHERE kind='transfer'", self::ORPHAN],
        ];
    }

    #[DataProvider('damage')]
    public function testImmutableClaimsMustMatchInBothDirections(string $change, string $message): void
    {
        $this->scenario->player($this->scenario->first, 'Ada', 0);
        $request = $this->credit('0');
        $this->app->players->finalizer->confirm(new TransferResult($request, Direction::TopUp, TransferStatus::Pending, '0'));
        $audit = new RestoredReferenceAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec($change));
        $this->rejectRestore($audit->verify(...), $message);
    }

    public function testTwoRequestsCannotShareTheSameProviderClaim(): void
    {
        $this->scenario->player($this->scenario->first, 'Ada', 0);
        foreach (['first', 'second'] as $id) {
            $result = new TransferResult($this->credit($id), Direction::TopUp, TransferStatus::Failed, $id);
            $this->app->players->finalizer->confirm($result);
        }
        $audit = new RestoredReferenceAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec("UPDATE player_records SET document=jsonb_set(document::jsonb, '{provider_ref}', '\"first\"')::text
            WHERE kind='transfer' AND id='second'"));
        $this->rejectRestore($audit->verify(...), self::MISMATCH);
    }

    public function testMissingReferencesAndUnrelatedEventClaimsAreValid(): void
    {
        $audit = new RestoredReferenceAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $this->scenario->player($this->scenario->first, 'Ada', 0);
        $request = $this->credit('without-reference');
        $this->acceptRestore($audit->verify(...));
        $players = $this->app->players;
        $result = new TransferResult($request, Direction::TopUp, TransferStatus::Succeeded);
        $event = VerifiedProviderEvent::authenticated($request->providerId, 'received');
        $players->finalizer->confirm($result, $event);
        $players->finalizer->confirm($result, $event);
        $players->finalizer->confirm(new TransferResult($request, Direction::TopUp, TransferStatus::Succeeded, 'late'));
        $this->acceptRestore($audit->verify(...));
        self::assertSame(['provider-event'], array_column($players->store->scan(RecordKind::Unique), 'scope'));
        self::assertNull($players->store->read(RecordKind::Transfer, $request->id->value)['provider_ref']);
        self::assertCount(1, $players->store->scan(RecordKind::Reconciliation));
    }

    public function testIndependentProvidersCanIssueTheSameReferenceAfterAnUnnumberedReply(): void
    {
        $this->scenario->player($this->scenario->first, 'Ada', 0);
        $request = $this->credit('first');
        $players = $this->app->players;
        $players->finalizer->confirm(new TransferResult($request, Direction::TopUp, TransferStatus::Pending));
        $audit = new RestoredReferenceAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $players->finalizer->confirm(new TransferResult($request, Direction::TopUp, TransferStatus::Failed, 'shared'));
        $provider = $this->createStub(TopUpProvider::class);
        $provider->method('id')->willReturn('second-provider');
        $registry = new ProviderRegistry($provider);
        $request = new TransferRequest(new OperationId('second'), $request->player, $request->amount, $provider->id());
        (new PlayerFundsService($players->store, $registry, $this->app->clock))->topUp($request, $provider);
        $result = new TransferResult($request, Direction::TopUp, TransferStatus::Failed, 'shared');
        (new TransferFinalizer($players->store, $registry, $this->app->clock))->confirm($result);
        self::assertCount(2, $players->store->scan(RecordKind::Unique));
        $this->acceptRestore($audit->verify(...));
    }

    public function testOmittingAWithdrawalReferenceAndReportingALateReplacementKeepItsFirstClaim(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 10);
        $request = $s->withdraw($s->first, 10, 'withdrawal');
        $players = $this->app->players;
        $reference = str_repeat('Є', 64);
        $pending = new TransferResult($request, Direction::Withdrawal, TransferStatus::Pending, $reference);
        $players->finalizer->confirm($pending);
        $audit = new RestoredReferenceAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $other = new TransferResult($request, Direction::Withdrawal, TransferStatus::Succeeded, 'replacement');
        $this->reject(fn (): mixed => $players->finalizer->confirm($other), DomainException::class);
        $this->acceptRestore($audit->verify(...));
        $players->finalizer->confirm(new TransferResult($request, Direction::Withdrawal, TransferStatus::Succeeded));
        $players->finalizer->confirm($other);
        $this->acceptRestore($audit->verify(...));
        self::assertSame($reference, $players->store->read(RecordKind::Transfer, 'withdrawal')['provider_ref']);
        self::assertCount(2, $players->store->scan(RecordKind::Unique));
        self::assertCount(1, $players->store->scan(RecordKind::Reconciliation));
    }

    public function testReferenceAuditCannotAdoptAWriterTransaction(): void
    {
        $unit = $this->app->unit;
        $unit->run(function () use ($unit): void {
            $audit = new RestoredReferenceAudit($unit);
            $this->reject($audit->verify(...), DomainException::class);
            self::assertTrue($unit->connection()->inTransaction());
            self::assertTrue($unit->writing());
        });
    }

    private function credit(string $id): TransferRequest
    {
        $players = $this->app->players;
        $request = new TransferRequest(new OperationId($id), $this->scenario->first->player, new Amount(new AssetId('CHIP'), 20), $players->provider->id());
        $players->funds->topUp($request, $players->provider);

        return $request;
    }
}
