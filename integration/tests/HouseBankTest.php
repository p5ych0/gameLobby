<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use InvalidArgumentException;
use P5ych0\CardGames\Table\HouseAccount;
use P5ych0\GameIntegration\Application;
use P5ych0\GameIntegration\Demo\Scenario;
use P5ych0\GameIntegration\Storage\Sql;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Profile\ProfileStatus;

final class HouseBankTest extends IntegrationTestCase
{
    public static function insufficientBanks(): iterable
    {
        yield 'missing house profile' => [false];
        yield 'underfunded house' => [true];
        yield 'blocked house' => [true, true];
    }

    #[DataProvider('insufficientBanks')]
    public function testInsufficientHouseBankCannotLeaveHalfCreatedMatch(bool $provisioned, bool $blocked = false): void
    {
        $s = $this->scenario;
        $s->seed();
        if ($provisioned) {
            $s->player($this->bank(), 'House bank', $blocked ? 5000 : 1000);
        }
        if ($blocked) {
            $this->app->players->profiles->changeStatus($this->bank()->player, ProfileStatus::Blocked);
        }
        $s->add('blackjack', profile: 'blackjack', fields: ['hands' => 1, 'bankChips' => 5000]);
        $s->open();
        $s->act('blackjack', $s->first, 'join', ['seat' => 1]);
        $s->act('blackjack', $s->second, 'join', ['seat' => 2]);
        $s->act('blackjack', $s->first, 'ready');
        $s->act('blackjack', $s->second, 'ready');
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $id = new ItemId('blackjack');
        $actor = $this->app->players->access->current($s->first);
        self::assertNotContains('start', $this->app->lobby->views->item($id, $actor)->engine->data['actions']);
        self::assertArrayNotHasKey('start', $this->app->lobby->commands->actions($id, $actor)->actions);
        $this->reject(fn (): mixed => $s->act('blackjack', $s->first, 'start'), DomainException::class);
        self::assertSame($before, $digest->all());
        self::assertSame(2000, $s->balance($s->first)->available->units);
        self::assertSame('waiting', $this->app->cards->runtime->store->find('table-blackjack')->status()->value);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testOwnerNaturalPaysThreeToTwoAgainstAnIndependentBankExactlyOnce(): void
    {
        $s = $this->scenario;
        $s->seed();
        $bank = $this->bank();
        $s->player($bank, 'House bank', 1000);
        $this->reject(fn (): mixed => $this->app->players->access->current($bank), InvalidArgumentException::class);
        $s->add('bj', profile: 'blackjack', fields: ['hands' => 1, 'bankChips' => 500]);
        $s->open();
        $s->act('bj', $s->first, 'join', ['seat' => 1]);
        $s->act('bj', $s->first, 'ready');
        $start = $s->act('bj', $s->first, 'start')['engine']['data'];
        self::assertSame(1000, $s->balance($bank)->reservedForPlay->units);
        self::assertSame(1000, $s->balance($s->first)->reservedForPlay->units);
        $this->natural($start['session_id']);
        $restored = new Application($this->app->unit->connection(), $this->app->clock);
        $play = new Scenario($restored);
        $bet = ['action' => 'bet', 'arguments' => ['amount' => 11]];
        $result = $play->act('bj', $play->first, 'act', $bet);
        self::assertSame('settling', $result['engine']['data']['status']);
        $match = $start['match_id'];
        self::assertSame([$match], $restored->cards->runtime->jobs->pending());
        $restored->settlements->run($match);
        $digest = new DatabaseDigest($restored->unit->connection());
        $paid = $digest->all();
        $this->app->settlements->run($match);
        self::assertSame($paid, $digest->all());
        self::assertSame(3033, $s->balance($s->first)->available->units);
        self::assertSame(1967, $s->balance($bank)->available->units);
        self::assertSame(0, $s->balance($s->first)->reservedForPlay->units);
        self::assertSame(0, $s->balance($bank)->reservedForPlay->units);
        self::assertSame(33, $restored->players->games->page($s->first, $s->first->player)->items[0]['net_units']);
        self::assertSame([], $restored->cards->runtime->jobs->pending());
        (new LedgerAudit($restored->players->store))->verify();
    }

    private function bank(): PlayerContext
    {
        return new PlayerContext(new PlayerId(HouseAccount::forOwner($this->scenario->first->player->value)), 'treasury');
    }

    /** Select a valid pre-bet permutation in the isolated fixture without replacing the uniform strategy. */
    private function natural(string $session): void
    {
        $this->app->unit->run(function () use ($session): void {
            $sql = new Sql($this->app->unit);
            $row = $sql->one('SELECT checkpoint FROM game_sessions WHERE id = ? FOR UPDATE', [$session]);
            $snapshot = json_decode($row['checkpoint'], true, 64, JSON_THROW_ON_ERROR);
            self::assertSame('uniform', $snapshot['setup']['options']['shuffle']);
            self::assertSame('betting', $snapshot['state']['state']['phase']);
            $deck = &$snapshot['state']['table']['deck'];
            $ids = [];
            foreach (['SA', 'D+', 'HK', 'C8'] as $code) {
                $ids[] = array_key_first(array_filter($deck['cards'], static fn (array $card): bool => $card['code'] === $code));
            }
            $deck['stock'] = [...array_values(array_diff($deck['stock'], $ids)), ...array_reverse($ids)];
            $sql->execute('UPDATE game_sessions SET checkpoint = ? WHERE id = ?', [json_encode($snapshot, JSON_THROW_ON_ERROR), $session]);
        });
    }
}
