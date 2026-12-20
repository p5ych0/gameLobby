<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use Generator;
use InvalidArgumentException;
use OverflowException;
use P5ych0\CardGames\Table\FundingCodec;
use P5ych0\CardGames\Table\SettlementPlan;
use P5ych0\CardGames\Table\TableMode;
use P5ych0\CardGames\Table\TableStatus;
use P5ych0\GameIntegration\Command\SettlementJobs;
use P5ych0\GameIntegration\Player\CardFunding;
use TypeError;
use ValueError;

/** Merge the current and archived plans of each table with all jobs and their dispatch rows. */
final readonly class RestoredSettlementAudit
{
    private const string JOB = 'Missing or unexpected settlement job.';
    private const string SCHEDULE = 'Missing or unexpected settlement schedule.';
    private const string PLAN = 'Invalid restored table settlement plan.';
    private const string PAID = 'Archived card plan differs from its settlement.';

    public function __construct(private PgUnit $unit)
    {
    }

    public function verify(): void
    {
        $this->unit->readSnapshot(function (): void {
            $sql = new Sql($this->unit);
            $now = $sql->one('SELECT work_time() AS now')['now'];
            $jobs = $this->jobs($sql);
            $games = new RestoredCardStarts(RestoredCardWork::tableCodec());
            $sql->execute(sprintf(<<<'SQL'
                DECLARE settlement_tables NO SCROLL CURSOR FOR
                SELECT %s FROM game_tables t %s
                ORDER BY t.id COLLATE "C"
                SQL, RestoredCardWork::COLUMNS, RestoredCardWork::PLACEMENT));
            while (($tables = $sql->rows('FETCH FORWARD 32 FROM settlement_tables')) !== []) {
                $active = [];
                foreach ($tables as $row) {
                    $table = json_decode($row['document'] ?? '', true, 64);
                    $lobby = $this->checkTable($row, $table ?? [], $jobs, $now);
                    if ($row['match_id'] !== null && $lobby !== null) {
                        $active[$row['match_id']] = [$row, $table, $lobby];
                    }
                }
                $games->verify($sql, $active);
            }
            if ($jobs->valid()) {
                if ($jobs->current()['table_id'] === null && $jobs->current()['receipt'] !== null) {
                    throw new DomainException(self::PAID);
                }
                throw new DomainException($jobs->current()['table_id'] === null ? self::SCHEDULE : self::JOB);
            }
        });
    }

    private function jobs(Sql $sql): Generator
    {
        $sql->execute(<<<'SQL'
            DECLARE restored_jobs NO SCROLL CURSOR FOR
            WITH hosted AS (
                SELECT s.id, s.instance_id, s.match_id, s.document
                FROM player_records s JOIN game_tables t ON t.id = s.instance_id
                WHERE s.kind = 'settlement' AND s.engine_id = 'cards'
            )
            SELECT j.*, w.subject, w.ready_at, w.deadline, w.lease, w.failures, h.id AS receipt,
                CASE WHEN h.document IS JSON OBJECT WITH UNIQUE KEYS THEN h.document::json->>'fingerprint' END AS paid
            FROM settlement_jobs j FULL JOIN (SELECT * FROM work_schedule WHERE kind = 'settlement') w
                ON j.match_id = w.subject
            FULL JOIN hosted h ON h.match_id = j.match_id AND h.instance_id = j.table_id
            ORDER BY j.table_id COLLATE "C" NULLS LAST
            SQL);
        while (($rows = $sql->rows('FETCH FORWARD 64 FROM restored_jobs')) !== []) {
            yield from $rows;
        }
    }

    private function checkTable(array $row, array $table, Generator $jobs, int $now): ?string
    {
        $settling = $row['status'] === TableStatus::Settling->value;
        if (($table['id'] ?? null) !== $row['id'] || ($table['status'] ?? null) !== $row['status']
            || !is_array($table['history'] ?? null) || !array_is_list($table['history'])
            || !array_key_exists('settlement', $table) || $settling !== isset($table['settlement'])) {
            throw new DomainException(self::PLAN);
        }
        if ($row['match_id'] === null && !$settling && $table['history'] === []) {
            return null;
        }
        $lobby = RestoredCardWork::placement($row, $table);
        $plans = [];
        foreach ($table['history'] as $data) {
            $this->add($plans, $data, $row['id'], true);
        }
        if ($settling) {
            $plan = $this->add($plans, $table['settlement'], $row['id'], false);
            $context = $table['match']['context'] ?? null;
            if ($row['match_id'] !== $plan->match->matchId || !is_array($context)
                || !RestoredFields::match($plan->match->toArray(), $context)) {
                throw new DomainException(self::PLAN);
            }
        }
        while ($plans !== []) {
            $job = $jobs->current() ?? throw new DomainException(self::JOB);
            if ($job['table_id'] !== $row['id'] || !isset($plans[$job['match_id']])) {
                throw new DomainException(self::JOB);
            }
            [$expected, $complete] = $plans[$job['match_id']];
            unset($plans[$job['match_id']]);
            $this->checkJob($row, $job, $expected, $complete, $now);
            $jobs->next();
        }

        return $lobby;
    }

    private function add(array &$plans, mixed $data, string $table, bool $complete): SettlementPlan
    {
        if (!RestoredCardWork::validScores($data)) {
            throw new DomainException(self::PLAN);
        }
        try {
            $plan = (new FundingCodec())->plan($data);
        } catch (InvalidArgumentException|OverflowException|TypeError|ValueError $error) {
            throw new DomainException(self::PLAN, previous: $error);
        }
        $match = $plan->match->matchId;
        if ($plan->match->tableId !== $table || isset($plans[$match]) || !RestoredFields::match($plan->toArray(), $data)) {
            throw new DomainException(self::PLAN);
        }
        $plans[$match] = [$plan, $complete];

        return $plan;
    }

    private function checkJob(array $row, array $job, SettlementPlan $plan, bool $complete, int $now): void
    {
        if ($job['complete'] !== $complete) {
            throw new DomainException('Settlement completion differs from the table.');
        }
        if ($job['room_id'] !== $row['room'] || $job['item_id'] !== $row['item']) {
            throw new DomainException('Settlement job targets another placement.');
        }
        if (!SettlementJobs::matches($plan, $job)) {
            throw new DomainException('Settlement job differs from the table plan.');
        }
        if (($job['subject'] !== null) !== !$complete) {
            throw new DomainException(self::SCHEDULE);
        }
        if (!$complete && ($job['deadline'] !== null || !RestoredCardWork::timely($job, $now, $now))) {
            throw new DomainException('Invalid restored settlement schedule.');
        }
        $this->receipt($plan, $job);
    }

    /** RestoredSettlements already checked the stored fingerprint against every payout and posting. */
    private function receipt(SettlementPlan $plan, array $job): void
    {
        $paid = $job['complete'] && $plan->mode === TableMode::ProfileReserved;
        if ($paid !== ($job['receipt'] !== null)) {
            throw new DomainException(self::PAID);
        }
        if (!$paid) {
            return;
        }
        try {
            $expected = CardFunding::result($plan);
        } catch (InvalidArgumentException|OverflowException|TypeError|ValueError $error) {
            throw new DomainException(self::PAID, previous: $error);
        }
        if ($job['receipt'] !== $expected->engine->matchKey($expected->matchId) || $job['paid'] !== $expected->fingerprint()) {
            throw new DomainException(self::PAID);
        }
    }
}
