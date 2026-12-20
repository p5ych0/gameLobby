<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredPendingClosureTest extends IntegrationTestCase
{
    public static function staleProjections(): array
    {
        return ['stale status' => ['failed', '1001'], 'stale owner' => ['pending', '1002']];
    }

    #[DataProvider('staleProjections')]
    public function testAPromiseStillPreventsClosureAfterRestoringDerivedColumns(string $state, string $owner): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $s->player($s->second, 'Bohdan', 0);
        $players = $this->app->players;
        $id = new OperationId('pending-credit');
        $request = new TransferRequest($id, $s->first->player, new Amount(new AssetId('CHIP'), 19), $players->provider->id());
        $players->funds->topUp($request, $players->provider);
        self::assertTrue($players->store->hasPendingTransfer($s->first->player));

        // Simulate stale derived columns only in the disposable integration database.
        $pdo = $this->app->unit->connection();
        $query = $pdo->prepare("UPDATE player_records SET state = ?, player_id = ? WHERE kind = 'transfer' AND id = ?");
        $query->execute([$state, $owner, $id->value]);
        self::assertSame(1, $query->rowCount());
        (new LedgerAudit($players->store))->verify();
        self::assertSame(19, $players->store->read(RecordKind::Capacity, 'CHIP')['pending']);
        $this->reject(
            static fn (): mixed => $players->profiles->changeStatus($s->first->player, ProfileStatus::Closed),
            DomainException::class
        );
        self::assertSame(ProfileStatus::Active, $players->profiles->get($s->first->player)->status);
        self::assertSame('pending', $players->store->read(RecordKind::Transfer, $id->value)['status']);
    }
}
