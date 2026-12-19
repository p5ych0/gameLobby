<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use P5ych0\GameIntegration\Application;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\Funds\MatchSettlement;
use P5ych0\GamePlayer\Funds\ParticipationRole;
use P5ych0\GamePlayer\Funds\Payout;
use P5ych0\GamePlayer\Funds\Settlements;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Identity\ReservationId;

final readonly class SettlementReplay
{
    public function run(Application $app, array $value, bool $reverse): void
    {
        $payouts = array_map(static fn (array $p): Payout => new Payout(new ReservationId($p['reservation_id']),
            new PlayerId($p['player_id']), new ParticipationId($p['participation_id']), Amount::fromArray($p['initial']),
            Amount::fromArray($p['returned']), ParticipationRole::from($p['role'])), $value['payouts']);
        $result = new MatchSettlement(new EngineReference($value['engine']['engine_id'], $value['engine']['instance_id']),
            $value['match_id'], $value['outcome'], $value['completed_at'], $reverse ? array_reverse($payouts) : $payouts);
        (new Settlements($app->players->store, clock: $app->clock))->settle($result);
    }
}
