<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Storage;

use P5ych0\CardGames\Table\Table;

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
    }
}
