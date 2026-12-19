<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests;

use DomainException;
use P5ych0\GameIntegration\Tests\Support\DatabaseDigest;
use P5ych0\GameIntegration\Tests\Support\RaceRunner;
use P5ych0\GameIntegration\Tests\Support\RaceTestCase;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\Funds\LedgerAudit;
use P5ych0\GamePlayer\Funds\MatchSettlement;
use P5ych0\GamePlayer\Funds\Payout;
use P5ych0\GamePlayer\Funds\PlayRequest;
use P5ych0\GamePlayer\Funds\Reservation;
use P5ych0\GamePlayer\Funds\ReservationState;
use P5ych0\GamePlayer\Funds\ReserveRepository;
use P5ych0\GamePlayer\Funds\Settlements;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Identity\ReservationId;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GamePlayer\Storage\RecordKind;
use P5ych0\GamePlayer\Transfer\Direction;
use P5ych0\GamePlayer\Transfer\TransferRepository;
use P5ych0\GamePlayer\Transfer\TransferRequest;
use P5ych0\GamePlayer\Transfer\TransferResult;
use P5ych0\GamePlayer\Transfer\TransferStatus;
use RuntimeException;

final class PlayerActivationRaceTest extends RaceTestCase
{
    private function hold(PlayerContext $player, string $instance): PlayRequest
    {
        $this->scenario->player($player, $instance, 100);
        $request = new PlayRequest(
            new ReservationId('hold-' . $instance),
            $player->player,
            new EngineReference('test-engine', $instance),
            new ParticipationId('entry-' . $instance),
            '1',
            new Amount(new AssetId('CHIP'), 100),
            $this->app->clock->now() + 600,
        );
        $this->app->players->reserves->reserve($request);

        return $request;
    }

    public function testConcurrentInstancesUseOnlyThePlayerStoreToSerializeActivation(): void
    {
        $s = $this->scenario;
        $left = $this->hold($s->first, 'left');
        $right = $this->hold($s->second, 'right');
        $players = $this->app->players;
        $repository = new ReserveRepository($players->store);
        $journal = $players->store->scan(RecordKind::Journal);
        $task = ['kind' => 'activate-reserve', 'matchId' => 'match-1'];
        $runner = new RaceRunner();
        $results = $runner->run($task + ['request' => $left->toArray()], $task + ['request' => $right->toArray()]);
        $this->successes($results, 1);
        $lost = $results[0]['ok'] ? 1 : 0;
        self::assertSame(DomainException::class, $results[$lost]['type']);
        [$winner, $loser] = $lost === 1 ? [$left, $right] : [$right, $left];
        self::assertSame(ReservationState::Active, $repository->get($winner->id)->state);
        self::assertSame(ReservationState::Held, $repository->get($loser->id)->state);
        self::assertNull($repository->get($loser->id)->matchId);
        self::assertSame(0, $this->countRows('game_sessions'));
        $retry = $task + ['request' => $winner->toArray()];
        $this->successes($runner->run($retry, $retry), 2);
        self::assertSame($journal, $players->store->scan(RecordKind::Journal));

        $payout = new Payout($winner->id, $winner->player, $winner->participation, $winner->amount, $winner->amount);
        $plan = new MatchSettlement($winner->engine, 'match-1', 'finished', $this->app->clock->now(), [$payout]);
        $settlements = new Settlements($players->store);
        self::assertSame($settlements->settle($plan)->toArray(), $settlements->settle($plan)->toArray());
        $players->reserves->release($loser->id);
        foreach ([$s->first, $s->second] as $actor) {
            self::assertSame(200, $s->balance($actor)->available->units);
            self::assertSame(0, $s->balance($actor)->reservedForPlay->units);
        }
        (new LedgerAudit($players->store))->verify();
    }

    public function testOuterRollbackRestoresTheHeldStateAndAllowsAnotherInstanceToBind(): void
    {
        $left = $this->hold($this->scenario->first, 'left');
        $right = $this->hold($this->scenario->second, 'right');
        $reserves = $this->app->players->reserves;
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->reject(function () use ($left, $reserves): void {
            $this->app->unit->run(function () use ($left, $reserves): void {
                self::assertSame(ReservationState::Active, $reserves->activate($left, 'match-1')->state);
                throw new RuntimeException('Abort the parent transaction.');
            });
        }, RuntimeException::class);
        self::assertSame($before, $digest->all());
        self::assertSame(ReservationState::Active, $reserves->activate($right, 'match-1')->state);
        $this->reject(fn (): Reservation => $reserves->activate($left, 'match-1'), DomainException::class);
        (new LedgerAudit($this->app->players->store))->verify();
    }

    public function testTwoDirectConfirmationsWithoutAReferencePostOnceAndPreserveThePendingReference(): void
    {
        $s = $this->scenario;
        $s->player($s->first, 'Ada', 0);
        $players = $this->app->players;
        $request = new TransferRequest(new OperationId('top-up'), $s->first->player,
            new Amount(new AssetId('CHIP'), 200), $players->provider->id());
        $players->funds->topUp($request, $players->provider);
        $players->finalizer->confirm(new TransferResult($request, Direction::TopUp, TransferStatus::Pending, 'R1'));
        $task = ['kind' => 'confirm-top-up', 'request' => $request->toArray(), 'reference' => null, 'status' => 'succeeded'];
        $runner = new RaceRunner();
        $this->successes($runner->run($task, $task), 2);
        $digest = new DatabaseDigest($this->app->unit->connection());
        $before = $digest->all();
        $this->successes($runner->run($task, $task), 2);
        self::assertSame($before, $digest->all());
        $operation = (new TransferRepository($players->store))->get($request->id);
        self::assertSame(TransferStatus::Succeeded, $operation->status);
        self::assertSame('R1', $operation->providerRef);
        self::assertSame([], $players->store->scan(RecordKind::Reconciliation));
        self::assertCount(1, $players->store->scan(RecordKind::Journal));
        self::assertSame(200, $s->balance($s->first)->available->units);
        (new LedgerAudit($players->store))->verify();
    }
}
