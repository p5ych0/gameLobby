<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use PDO;
use PDOStatement;
use P5ych0\CardGames\Table\HouseAccount;
use P5ych0\GameIntegration\Storage\RestoredCardHistoryAudit;
use P5ych0\GameIntegration\Storage\RestoredDatabaseAudit;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\IntegrationTestCase;
use P5ych0\GameIntegration\Tests\Support\MixedListingCounter;
use P5ych0\GameIntegration\Tests\Support\MixedListingStatement;
use P5ych0\GameIntegration\Tests\Support\RestoreChecks;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\Funds\MatchSettlement;
use P5ych0\GamePlayer\Funds\Payout;
use P5ych0\GamePlayer\Funds\PlayRequest;
use P5ych0\GamePlayer\Funds\Settlements;
use P5ych0\GamePlayer\History\GameFinish;
use P5ych0\GamePlayer\History\GameStart;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Identity\ReservationId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Storage\RecordKind;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoredCardHistoryTest extends IntegrationTestCase
{
    use RestoreChecks;

    private const string MISSING = 'Settled card participation has no matching game history.';
    private const string STATUS = 'Card game status differs from its outcome.';

    public function testCancelledBlackjackRefundHasOnePersonalHistoryEvenAfterReplay(): void
    {
        $s = $this->scenario;
        $s->seed();
        $bank = new PlayerContext(new PlayerId(HouseAccount::forOwner($s->first->player->value)), 'treasury');
        $s->player($bank, 'House bank', 1000);
        $s->add('bj', profile: 'blackjack', fields: ['hands' => 1, 'bankChips' => 500]);
        $s->open();
        $s->act('bj', $s->first, 'join', ['seat' => 1]);
        $s->act('bj', $s->first, 'ready');
        $start = $s->act('bj', $s->first, 'start')['engine']['data'];
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $s->act('bj', $s->first, 'cancel');
        $this->app->settlements->run($start['match_id']);
        $digest = new DatabaseDigest($this->app->unit->connection());
        $paid = $digest->all();
        $this->app->settlements->run($start['match_id']);
        self::assertSame($paid, $digest->all());
        $store = $this->app->players->store;
        $games = $store->scan(RecordKind::Game);
        self::assertCount(1, $games);
        $id = array_key_first($games);
        $game = $games[$id];
        self::assertSame('cancelled', $game['finish']['outcome']);
        self::assertSame('cancelled', $game['finish']['status']);
        self::assertSame($game['start']['buy_in'], $game['finish']['returned']);
        self::assertSame(3000, $s->balance($s->first)->available->units);
        self::assertSame(2000, $s->balance($bank)->available->units);
        $this->acceptRestore($audit->verify(...));
        $game['finish']['status'] = 'completed';
        $this->app->unit->run(fn (): mixed => $store->replace(RecordKind::Game, $id, $game));
        $this->rejectRestore($audit->verify(...), self::STATUS);
    }

    public static function engines(): array
    {
        return [['cards'], ['other']];
    }

    public function testEncodedHistoryFilterIsNotTheRawMatchIdentifier(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $start = new GameStart(new EngineReference('cards', 'instance'), 'match/тест', 'practice',
            $s->first->player, new ParticipationId('seat'), 100);
        $this->app->players->games->start($start);
        $this->app->players->games->finish($start, new GameFinish(101, 'finished'));
        $db = $this->app->unit->connection();
        self::assertSame(rawurlencode($start->matchId), $db->query("SELECT match_id FROM player_history WHERE kind = 'game'")->fetchColumn());
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $db->exec("UPDATE player_history SET match_id = 'wrong' WHERE kind = 'game'"));
        $this->rejectRestore($audit->verify(...), 'Player history differs from its source records.');
    }

    #[DataProvider('engines')]
    public function testCardStatusRuleIsIndependentOfMoneyAndLocalToTheAdapter(string $engine): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $start = new GameStart(new EngineReference($engine, 'instance'), 'match', 'practice', $s->first->player,
            new ParticipationId('seat'), 100);
        $players = $this->app->players;
        $players->games->start($start);
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $players->games->finish($start, new GameFinish(101, 'cancelled'));
        if ($engine === 'cards') {
            $this->rejectRestore($audit->verify(...), self::STATUS);
        } else {
            $this->acceptRestore($audit->verify(...));
        }
    }

    #[DataProvider('engines')]
    public function testOnlyCardPayoutsRequireGameHistoryEvenWhenThePlayerReceivedZero(string $engine): void
    {
        $s = $this->scenario;
        $s->seed();
        $this->settleWithZeroReturn($engine);
        $audit = new RestoredDatabaseAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        $page = $this->app->players->games->page($s->first, $s->first->player);
        self::assertSame(0, $page->items[0]['returned']['units']);
        $db = $this->app->unit->connection();
        self::assertSame(1, $db->exec("DELETE FROM player_history WHERE kind = 'game' AND player_id = '1001'"));
        self::assertSame(1, $db->exec("DELETE FROM player_records WHERE kind = 'game' AND player_id = '1001'"));
        if ($engine === 'cards') {
            $this->rejectRestore($audit->verify(...), self::MISSING);
        } else {
            $this->acceptRestore($audit->verify(...));
        }
    }

    public static function brokenLinks(): array
    {
        return [
            'missing personal projection' => ["DELETE FROM player_history WHERE kind = 'game' AND player_id = '1002'"],
            'missing game payout' => ["DELETE FROM player_records WHERE kind = 'settlement'"],
            'payout without reservation' => ["DELETE FROM player_records WHERE kind = 'reserve' AND player_id = '1001'"],
            'wrong participation' => ["UPDATE player_records SET participation_id = 'different' WHERE kind = 'game' AND player_id = '1001'"],
        ];
    }

    #[DataProvider('brokenLinks')]
    public function testReverseCheckRequiresBothFinancialLinksAndThePersonalProjection(string $mutation): void
    {
        $this->table();
        $this->app->settlements->run($this->finish());
        $audit = new RestoredCardHistoryAudit($this->app->unit);
        $this->acceptRestore($audit->verify(...));
        self::assertSame(1, $this->app->unit->connection()->exec($mutation));
        $this->rejectRestore($audit->verify(...), self::MISSING);
    }

    public function testSecondHistoryBatchUsesNoPerParticipationReads(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $engine = new EngineReference('cards', 'instance');
        $players = $this->app->players;
        for ($index = 0; $index <= 256; ++$index) {
            $start = new GameStart($engine, 'match-' . $index, 'practice', $s->first->player,
                new ParticipationId('seat-' . $index), 100);
            $players->games->start($start);
        }
        $db = $this->app->unit->connection();
        $counter = new MixedListingCounter();
        $audit = new RestoredCardHistoryAudit($this->app->unit);
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MixedListingStatement::class, [$counter]]);
        try {
            $audit->verify();
        } finally {
            $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        self::assertSame(4, $counter->queries);
        $players->games->finish($start, new GameFinish(101, 'cancelled'));
        $this->rejectRestore($audit->verify(...), self::STATUS);
    }

    /** Use exact domain payouts to cover a zero return without choosing a random deal. */
    private function settleWithZeroReturn(string $engine): void
    {
        $players = $this->app->players;
        $chip = new AssetId('CHIP');
        $reference = new EngineReference($engine, 'instance');
        $now = $this->app->clock->now();
        $starts = $payouts = [];
        foreach ([$this->scenario->first, $this->scenario->second] as $index => $actor) {
            $request = new PlayRequest(new ReservationId('reserve-' . $index), $actor->player, $reference,
                new ParticipationId('seat-' . $index), (string) ($index + 1), new Amount($chip, 1000), $now + 60);
            $players->reserves->reserve($request);
            $players->reserves->activate($request, 'match');
            $start = new GameStart($reference, 'match', 'holdem', $actor->player, $request->participation, $now, $request->amount);
            $players->games->start($start);
            $starts[] = $start;
            $payouts[] = new Payout($request->id, $actor->player, $request->participation, $request->amount, new Amount($chip, $index * 2000));
        }
        $plan = new MatchSettlement($reference, 'match', 'finished', $now, $payouts);
        $settlements = new Settlements($players->store, clock: $this->app->clock);
        $receipt = $settlements->settle($plan);
        foreach ($starts as $index => $start) {
            $players->games->finish($start, new GameFinish($now, $plan->outcome, returned: $payouts[$index]->returned,
                ledgerEntries: array_values($receipt->ledgerEntries)));
        }
    }
}
