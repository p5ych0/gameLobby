<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use P5ych0\CardGames\Table\Table;
use P5ych0\CardGames\Table\TableStatus;

final readonly class SeatRows
{
    private Sql $sql;

    public function __construct(private PgUnit $unit)
    {
        $this->sql = new Sql($unit);
    }

    public function save(Table $table): void
    {
        $this->unit->requireWrite();
        $this->sql->execute('DELETE FROM table_seats WHERE table_id = ?', [$table->id]);
        foreach ($table->seats() as $seat) {
            $this->sql->execute('INSERT INTO table_seats (table_id, seat_number, player_id, participation_id, reservation_id)
                VALUES (?, ?, ?, ?, ?)', [$table->id, $seat->number, $seat->playerId, $seat->participationId, $seat->reservation?->request->id]);
        }
        $this->schedule($table);
    }

    private function schedule(Table $table): void
    {
        if ($table->seats() === [] || !in_array($table->status(), [TableStatus::Waiting, TableStatus::Running, TableStatus::Paused], true)) {
            $this->sql->execute("DELETE FROM work_schedule WHERE kind = 'maintenance' AND subject = ?", [$table->id]);

            return;
        }
        $deadlines = [];
        foreach ($table->seats() as $seat) {
            if ($table->status() === TableStatus::Waiting) {
                $deadlines[] = $seat->reservation?->request->expiresAt;
                $deadlines[] = $seat->confirmationUntil;
                $deadlines[] = $seat->disconnectedUntil;
            } elseif ($table->status() === TableStatus::Running && $seat->disconnectedUntil !== null
                && !$table->match()->timeoutProcessed($seat->playerId, $seat->disconnectedUntil)) {
                $deadlines[] = $seat->disconnectedUntil;
            }
        }
        $times = array_filter($deadlines, static fn (?int $time): bool => $time !== null);
        $deadline = $times === [] ? null : min($times);
        // A simultaneous access change or interrupted job may need an earlier check.
        $this->sql->execute(<<<'SQL'
            INSERT INTO work_schedule(kind, subject, ready_at, deadline)
            VALUES ('maintenance', ?, maintenance_time(?, ?, NULL), ?)
            ON CONFLICT (kind, subject) DO UPDATE SET deadline = EXCLUDED.deadline, lease = NULL, failures = 0,
                ready_at = least(work_schedule.ready_at, EXCLUDED.ready_at, CASE WHEN work_schedule.lease IS NOT NULL THEN work_time() END)
            SQL, [$table->id, $table->id, $deadline, $deadline]);
    }
}
