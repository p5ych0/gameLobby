<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GamePlayer\Funds\LedgerAudit;

final class HouseBankTest extends IntegrationTestCase
{
    public function testInsufficientHouseBankCannotLeaveHalfCreatedMatch(): void
    {
        $s = $this->scenario;
        $s->seed();
        $s->add('blackjack', profile: 'blackjack', fields: ['hands' => 1, 'bankChips' => 5000]);
        $s->open();
        $s->act('blackjack', $s->first, 'join', ['seat' => 1]);
        $s->act('blackjack', $s->second, 'join', ['seat' => 2]);
        $s->act('blackjack', $s->first, 'ready');
        $s->act('blackjack', $s->second, 'ready');
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->reject(fn (): mixed => $s->act('blackjack', $s->first, 'start'), DomainException::class);
        self::assertSame($before, $digest->all());
        self::assertSame(2000, $s->balance($s->first)->available->units);
        self::assertSame('waiting', $this->app->cards->runtime->store->find('table-blackjack')->status()->value);
        (new LedgerAudit($this->app->players->store))->verify();
    }
}
