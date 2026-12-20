<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use DomainException;
use InvalidArgumentException;
use OverflowException;
use P5ych0\CardGames\Table\MatchRoster;
use P5ych0\CardGames\Table\TableCodec;
use P5ych0\CardGames\Table\TableStatus;
use TypeError;
use ValueError;

final readonly class RestoredMaintenanceAudit
{
    private const string MISSING = 'Missing or unexpected table maintenance work.';
    private const string INVALID = 'Invalid restored table maintenance schedule.';

    public function __construct(private PgUnit $unit)
    {
    }

    public function verify(): void
    {
        $this->unit->readSnapshot(function (): void {
            $sql = new Sql($this->unit);
            $codec = RestoredCardWork::tableCodec();
            // checked() may already have consumed past grants. Future grants still bound the next ordinary check.
            $sql->execute(sprintf(<<<'SQL'
                DECLARE restored_maintenance NO SCROLL CURSOR FOR
                SELECT %s, w.subject, w.deadline, w.ready_at, w.failures, w.lease, work_time() AS now,
                    CASE WHEN w.subject IS NOT NULL THEN maintenance_time(w.subject, w.deadline, work_time()) END AS latest
                FROM game_tables t FULL JOIN (SELECT * FROM work_schedule WHERE kind = 'maintenance') w ON w.subject = t.id
                %s
                SQL, RestoredCardWork::COLUMNS, RestoredCardWork::PLACEMENT));
            while (($rows = $sql->rows('FETCH FORWARD 32 FROM restored_maintenance')) !== []) {
                foreach ($rows as $row) {
                    $this->check($row, $codec);
                }
            }
        });
    }

    private function check(array $row, TableCodec $codec): void
    {
        if ($row['id'] === null) {
            throw new DomainException(self::MISSING);
        }
        $table = json_decode($row['document'] ?? '', true, 64);
        $status = TableStatus::tryFrom($row['status']);
        if ($status === null || ($table['status'] ?? null) !== $row['status'] || !is_array($table['seats'] ?? null)) {
            throw new DomainException(self::INVALID);
        }
        if (SeatRows::needsMaintenance($status, $table['seats']) !== ($row['subject'] !== null)) {
            throw new DomainException(self::MISSING);
        }
        if ($row['subject'] === null) {
            return;
        }
        RestoredCardWork::placement($row, $table);
        try {
            $seats = array_map($codec->seat(...), $table['seats']);
            $roster = new MatchRoster($seats);
            $deadline = SeatRows::deadline($status, $seats,
                static fn (string $player, int $time): bool => ($table['match']['timeouts'][$roster->local($player)] ?? null) === $time);
        } catch (InvalidArgumentException|OverflowException|TypeError|ValueError $error) {
            throw new DomainException(self::INVALID, previous: $error);
        }
        if ($row['deadline'] !== $deadline || !RestoredCardWork::timely($row, $row['now'], $row['latest'])) {
            throw new DomainException(self::INVALID);
        }
    }
}
