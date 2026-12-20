<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Player;

use DomainException;
use P5ych0\CardGames\Table\FundingAmount;
use P5ych0\CardGames\Table\HouseAccount;
use P5ych0\CardGames\Table\MatchContext;
use P5ych0\CardGames\Table\PlayReservation;
use P5ych0\CardGames\Table\ReservationPort;
use P5ych0\CardGames\Table\ReservationRequest;
use P5ych0\CardGames\Table\SettlementEntry;
use P5ych0\CardGames\Table\SettlementPlan;
use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\TableMode;
use P5ych0\GameIntegration\Storage\PgPlayerStore;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GamePlayer\Funds\Accounts;
use P5ych0\GamePlayer\Funds\Amount;
use P5ych0\GamePlayer\Funds\AssetId;
use P5ych0\GamePlayer\Funds\EngineReference;
use P5ych0\GamePlayer\Funds\MatchSettlement;
use P5ych0\GamePlayer\Funds\ParticipationRole;
use P5ych0\GamePlayer\Funds\Payout;
use P5ych0\GamePlayer\Funds\PlayRequest;
use P5ych0\GamePlayer\Funds\Reservations;
use P5ych0\GamePlayer\Funds\Settlements;
use P5ych0\GamePlayer\Identity\ParticipationId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Identity\ReservationId;
use P5ych0\GamePlayer\Profile\ProfileStatus;
use P5ych0\GamePlayer\Runtime\Clock;
use P5ych0\GamePlayer\Storage\RecordKind;

/** FundingAmount already uses CHIP half-units; it must never be multiplied twice. */
final readonly class CardFunding implements ReservationPort
{
    private Reservations $reserves;

    public function __construct(private PgPlayerStore $store, private Clock $clock)
    {
        $this->reserves = new Reservations($store, $clock);
    }

    public function transaction(): PgUnit
    {
        return $this->store->transaction();
    }

    public function canFundHouse(Table $table): bool
    {
        $config = $table->config();
        if ($config->profile !== 'blackjack' || $config->funding->mode !== TableMode::ProfileReserved) {
            return true;
        }
        $bank = new PlayerId(HouseAccount::forOwner($table->ownerId));
        $profile = $this->store->read(RecordKind::Profile, $bank->value);
        if (($profile['status'] ?? null) !== ProfileStatus::Active->value) {
            return false;
        }
        $required = FundingAmount::wholeChips($config->options['bank']);
        $balance = (new Accounts($this->store))->balance($bank, new AssetId($required->asset));

        return $balance->available->units >= $required->units;
    }

    public function reserve(ReservationRequest $request): PlayReservation
    {
        if ($request->seatId === 'house' && $this->store->read(RecordKind::Profile, $request->playerId) === null) {
            throw new DomainException('A funded table requires a provisioned house account.');
        }
        $this->reserves->reserve($this->request($request));
        $this->transaction()->faults->hit('after-reserve');

        return new PlayReservation($request);
    }

    public function activate(PlayReservation $reservation, MatchContext $match): PlayReservation
    {
        $this->reserves->activate($this->request($reservation->request), $match->matchId);

        return new PlayReservation($reservation->request, $match->matchId);
    }

    public function release(PlayReservation $reservation, string $reason): void
    {
        $this->reserves->release(new ReservationId($reservation->request->id), $reason === 'expired');
    }

    public function settle(SettlementPlan $plan): void
    {
        (new Settlements($this->store, clock: $this->clock))->settle(self::result($plan));
    }

    public static function result(SettlementPlan $plan): MatchSettlement
    {
        $payouts = array_map(static fn (SettlementEntry $entry): Payout => new Payout(new ReservationId($entry->reservationId),
            new PlayerId($entry->playerId), new ParticipationId($entry->participationId),
            new Amount(new AssetId($entry->initial->asset), $entry->initial->units),
            new Amount(new AssetId($entry->returned->asset), $entry->returned->units),
            $entry->house ? ParticipationRole::House : ParticipationRole::Player), $plan->entries);

        return new MatchSettlement(new EngineReference('cards', $plan->match->tableId), $plan->match->matchId, $plan->outcome, $plan->completedAt, $payouts);
    }

    private function request(ReservationRequest $request): PlayRequest
    {
        return new PlayRequest(new ReservationId($request->id), new PlayerId($request->playerId), new EngineReference('cards', $request->tableId),
            new ParticipationId($request->participationId), $request->seatId,
            new Amount(new AssetId($request->amount->asset), $request->amount->units), $request->expiresAt,
            $request->seatId === 'house' ? ParticipationRole::House : ParticipationRole::Player);
    }
}
