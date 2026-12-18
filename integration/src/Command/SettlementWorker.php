<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

use DomainException;
use P5ych0\CardGames\Table\TableActor;
use P5ych0\CardGames\Table\TableCommand;
use P5ych0\CardGames\Table\TableOperation;
use P5ych0\GameIntegration\Cards\CardRuntime;
use P5ych0\GameIntegration\Player\HostAccess;
use P5ych0\GameLobby\Catalog\LobbyApplication;
use P5ych0\GameLobby\Identity\ItemId;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\PlayerContext;

final readonly class SettlementWorker
{
    public function __construct(private CardRuntime $cards, private LobbyApplication $lobby, private HostAccess $identities)
    {
    }

    public function run(string $matchId): array
    {
        return $this->cards->unit->run(function () use ($matchId): array {
            $job = $this->cards->jobs->get($matchId);
            $this->cards->unit->lock('catalog-room', $job['room_id'], true);
            $this->cards->unit->lock('catalog-item', $job['item_id']);
            $table = $this->cards->store->find($job['table_id']);
            $this->cards->unit->lock('settlement-job', $matchId);
            $job = $this->cards->jobs->get($matchId);
            if ($job['complete']) {
                return ['matchId' => $matchId, 'complete' => true];
            }
            $plan = $table->settlement();
            if ($plan === null || $plan->match->matchId !== $matchId || $plan->fingerprint() !== $job['fingerprint']
                || json_encode($plan->toArray(), JSON_THROW_ON_ERROR) !== $job['plan']) {
                throw new DomainException('The durable job differs from the validated final table result.');
            }
            $this->cards->locks->acquire($table);
            $this->cards->tables->execute(new TableCommand($table->id, $table->revision(), TableOperation::Settle), TableActor::system());
            $this->cards->history->finish($table, $plan);
            $this->cards->jobs->complete($matchId);
            $owner = $this->identities->current(new PlayerContext(new PlayerId($table->ownerId), 'settlement-worker'));
            $this->lobby->commands->synchronize(new ItemId($job['item_id']), $owner);

            return ['matchId' => $matchId, 'complete' => true];
        });
    }
}
