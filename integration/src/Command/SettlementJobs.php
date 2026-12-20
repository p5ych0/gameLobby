<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

use DomainException;
use P5ych0\CardGames\Table\SettlementPlan;
use P5ych0\CardGames\Table\Table;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\Sql;

final readonly class SettlementJobs
{
    private Sql $sql;

    public function __construct(private PgUnit $unit)
    {
        $this->sql = new Sql($unit);
    }

    public function schedule(Table $table): void
    {
        $plan = $table->settlement();
        if ($plan === null) {
            return;
        }
        $this->unit->requireWrite();
        $placement = $this->sql->one("SELECT id, room_id FROM catalog_records WHERE kind = 'item' AND engine_id = 'cards' AND instance_id = ?",
            [$table->id]) ?? throw new DomainException('Cannot schedule an unplaced engine.');
        $statement = $this->sql->execute('INSERT INTO settlement_jobs (match_id, table_id, room_id, item_id, fingerprint, plan)
            VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (match_id) DO NOTHING', [$plan->match->matchId, $table->id, $placement['room_id'],
            $placement['id'], $plan->fingerprint(), json_encode($plan->toArray(), JSON_THROW_ON_ERROR)]);
        if ($statement->rowCount() === 0 && $this->get($plan->match->matchId)['fingerprint'] !== $plan->fingerprint()) {
            throw new DomainException('A match already has different durable settlement work.');
        }
    }

    public function get(string $matchId): array
    {
        return $this->sql->one('SELECT * FROM settlement_jobs WHERE match_id = ?', [$matchId]) ?? throw new DomainException('Unknown settlement job.');
    }

    /** The worker compares the exact serialized plan as well as its digest. */
    public static function matches(SettlementPlan $plan, array $job): bool
    {
        return $plan->match->matchId === $job['match_id'] && $plan->match->tableId === $job['table_id']
            && $plan->fingerprint() === $job['fingerprint']
            && json_encode($plan->toArray(), JSON_THROW_ON_ERROR) === $job['plan'];
    }

    public function complete(string $matchId): void
    {
        $this->unit->requireWrite();
        $this->sql->execute('UPDATE settlement_jobs SET complete = true WHERE match_id = ?', [$matchId]);
    }

    public function pending(): array
    {
        return array_column($this->sql->rows('SELECT match_id FROM settlement_jobs WHERE NOT complete ORDER BY match_id'), 'match_id');
    }
}
