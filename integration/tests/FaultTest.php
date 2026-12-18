<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

final class FaultTest extends IntegrationTestCase
{
    public function testCreatedEngineAndQuotaRollbackBeforePublication(): void
    {
        $this->scenario->seed();
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->app->unit->faults->arm('after-engine');
        $this->reject(fn (): mixed => $this->scenario->add(), RuntimeException::class);
        self::assertSame($before, $digest->all());
        self::assertSame('table-holdem-one', $this->scenario->add()['engine']['id']);
    }

    #[DataProvider('joinFaults')]
    public function testSeatReserveJournalAndReceiptRollbackTogether(string $point): void
    {
        $this->table();
        $command = $this->scenario->envelope('holdem-one', $this->scenario->first, 'join', ['seat' => 2]);
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->app->unit->faults->arm($point);
        $this->reject(fn (): mixed => $this->app->commands->execute($this->scenario->first, $command), RuntimeException::class);
        self::assertSame($before, $digest->all());
        self::assertSame(3000, $this->scenario->balance($this->scenario->first)->available->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public static function joinFaults(): array
    {
        return [['after-reserve'], ['before-commit']];
    }

    public function testNewSessionAndAllActivationsRollbackTogether(): void
    {
        $this->table();
        $this->ready();
        $command = $this->scenario->envelope('holdem-one', $this->scenario->first, 'start');
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->app->unit->faults->arm('after-session');
        $this->reject(fn (): mixed => $this->app->commands->execute($this->scenario->first, $command), RuntimeException::class);
        self::assertSame($before, $digest->all());
        self::assertSame('waiting', $this->app->cards->runtime->store->find('table-holdem-one')->status()->value);
    }

    public function testFirstPayoutFailureLeavesRecoverableSettlingWork(): void
    {
        $this->table();
        $match = $this->finish();
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->app->unit->faults->arm('after-first-payout');
        $this->reject(fn (): mixed => $this->app->settlements->run($match), RuntimeException::class);
        self::assertSame($before, $digest->all());
        self::assertSame([$match], $this->app->cards->runtime->jobs->pending());
        $this->app->settlements->run($match);
        self::assertSame([], $this->app->cards->runtime->jobs->pending());
        self::assertSame(2990, $this->scenario->balance($this->scenario->first)->available->units);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testLostResponseAfterCommitReturnsTheOriginalReceipt(): void
    {
        $this->table();
        $command = $this->scenario->envelope('holdem-one', $this->scenario->first, 'join', ['seat' => 2]);
        $this->app->unit->faults->arm('after-commit');
        $this->reject(fn (): mixed => $this->app->commands->execute($this->scenario->first, $command), RuntimeException::class);
        $digest = new DatabaseDigest($this->app->unit->connection());
        $committed = $digest->all();
        $receipt = $this->app->commands->execute($this->scenario->first, $command);
        self::assertSame(1, $receipt['engine']['data']['occupied']);
        self::assertSame($committed, $digest->all());
        self::assertSame(1800, $this->scenario->balance($this->scenario->first)->available->units);
    }
}
