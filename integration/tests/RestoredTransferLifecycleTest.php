<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Player\ProviderMode;
use P5ych0\GameIntegration\Runtime\Clock;
use P5ych0\GameIntegration\Storage\Connection;
use P5ych0\GameIntegration\Storage\RestoredTransferAudit;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\Direction;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredTransferLifecycleTest extends RaceTestCase
{
    public static function directions(): array
    {
        return [[Direction::TopUp], [Direction::Withdrawal]];
    }

    private function intent(Direction $direction): TransferRequest
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', $direction === Direction::Withdrawal ? 10 : 0);
        $s->player($s->second, 'Bohdan', 0);
        if ($direction === Direction::Withdrawal) {
            return $s->withdraw($s->first, 10, '42');
        }
        $players = $this->app->players;
        $request = new TransferRequest(new OperationId('42'), $s->first->player, new Amount(new AssetId('CHIP'), 20), $players->provider->id());
        $players->funds->topUp($request, $players->provider);

        return $request;
    }

    private function corruptMetadata(string $state): void
    {
        $statement = $this->app->unit->connection()->prepare(
            "UPDATE player_records SET player_id = '1002', state = ? WHERE kind = 'transfer' AND id = '42'"
        );
        $statement->execute([$state]);
        self::assertSame(1, $statement->rowCount());
    }

    #[DataProvider('directions')]
    public function testOnlyTheDocumentOwnerHasAnOutstandingTransfer(Direction $direction): void
    {
        $this->intent($direction);
        $this->corruptMetadata('pending');
        $s = $this->scenario;
        $players = $this->app->players;
        self::assertTrue($players->store->hasPendingTransfer($s->first->player));
        self::assertFalse($players->store->hasPendingTransfer($s->second->player));
        $players->profiles->changeStatus($s->second->player, ProfileStatus::Closed);
        $this->reject(fn (): mixed => $players->profiles->changeStatus($s->first->player, ProfileStatus::Closed), DomainException::class);
        self::assertSame(ProfileStatus::Active, $players->profiles->get($s->first->player)->status);
        self::assertSame(ProfileStatus::Closed, $players->profiles->get($s->second->player)->status);
    }

    #[DataProvider('directions')]
    public function testRemoteSuccessAndRestartDespiteStaleMetadataAreExactlyOnce(Direction $direction): void
    {
        $request = $this->intent($direction);
        $lost = new Application((new Connection())->open(), $this->app->clock, providerMode: ProviderMode::TimeoutAfterSuccess);
        self::assertSame(TransferStatus::Pending, $lost->players->worker->dispatch($request->id)->status);
        $this->corruptMetadata('failed');
        $s = $this->scenario;
        $players = (new Application((new Connection())->open(), new Clock($this->app->clock->now() + 30)))->players;
        self::assertTrue($players->store->hasPendingTransfer($s->first->player));
        $this->reject(fn (): mixed => $players->profiles->changeStatus($request->player, ProfileStatus::Closed), DomainException::class);
        self::assertSame(TransferStatus::Succeeded, $players->worker->dispatch($request->id)->status);
        self::assertFalse($players->store->hasPendingTransfer($request->player));
        $result = $players->provider->status($request->id);
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        self::assertSame(TransferStatus::Succeeded, $players->finalizer->confirm($result)->status);
        self::assertSame(TransferStatus::Succeeded, $players->worker->dispatch($request->id)->status);
        self::assertSame($before, $digest->all());
        self::assertSame($direction === Direction::TopUp ? 20 : 0, $s->balance($s->first)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForWithdrawal->units);
        self::assertSame(0, $players->store->read(RecordKind::Capacity, 'CHIP')['pending']);
        self::assertTrue($players->store->read(RecordKind::Outbox, '42')['complete']);
        self::assertCount($direction === Direction::TopUp ? 1 : 3, $players->store->scan(RecordKind::Journal));
        self::assertSame($direction === Direction::TopUp ? 1 : 2, $this->countRows('provider_remote'));
        (new RestoredTransferAudit($players->store->transaction()))->verify();
        if ($direction === Direction::Withdrawal) {
            $players->profiles->changeStatus($request->player, ProfileStatus::Closed);
        }
        (new LedgerAudit($players->store))->verify();
    }

    public function testClosureRacingCompletionNeverStrandsPromisedCredit(): void
    {
        $request = $this->intent(Direction::TopUp);
        $this->corruptMetadata('failed');
        $results = (new RaceRunner())->run(
            ['kind' => 'status', 'status' => 'closed'],
            ['kind' => 'dispatch', 'id' => '42']
        );
        $this->successes($results, 1);
        self::assertSame(DomainException::class, $results[0]['type']);
        self::assertTrue($results[1]['ok']);
        $players = $this->app->players;
        self::assertSame(ProfileStatus::Active, $players->profiles->get($request->player)->status);
        self::assertSame('succeeded', $players->store->read(RecordKind::Transfer, '42')['status']);
        self::assertSame(20, $this->scenario->balance($this->scenario->first)->available->units);
        self::assertSame(1, $this->countRows('provider_remote'));
    }

    public function testStalePendingProjectionCannotStrandARefusedTransfer(): void
    {
        $request = $this->intent(Direction::TopUp);
        $players = (new Application((new Connection())->open(), $this->app->clock, providerMode: ProviderMode::Refused))->players;
        self::assertSame(TransferStatus::Failed, $players->worker->dispatch($request->id)->status);
        $this->corruptMetadata('pending');
        self::assertFalse($players->store->hasPendingTransfer($this->scenario->second->player));
        $players->profiles->changeStatus($request->player, ProfileStatus::Closed);
        self::assertSame(ProfileStatus::Closed, $players->profiles->get($request->player)->status);
        (new LedgerAudit($players->store))->verify();
    }
}
