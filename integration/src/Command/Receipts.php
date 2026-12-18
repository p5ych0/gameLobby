<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

use DomainException;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameIntegration\Storage\Sql;
use P5ych0\GameLobby\Access\AccessContext;

final readonly class Receipts
{
    private Sql $sql;

    public function __construct(private PgUnit $unit)
    {
        $this->sql = new Sql($unit);
    }

    public function find(CommandEnvelope $command, AccessContext $actor): ?array
    {
        $key = json_encode([$actor->requirePlayer(), $command->target, $command->id->value], JSON_THROW_ON_ERROR);
        $this->unit->lock('receipt', $key);
        $row = $this->sql->one('SELECT * FROM command_receipts WHERE actor_id = ? AND target_id = ? AND command_id = ?',
            [$actor->playerId, $command->target, $command->id->value]);
        if ($row === null) {
            return null;
        }
        if ($row['fingerprint'] !== $command->fingerprint()) {
            throw new DomainException('The command key was reused with a different body or expected revision.');
        }
        $grant = $this->sql->one('SELECT controller_id FROM controller_grants WHERE target_id = ? AND player_id = ?',
            [$command->target, $actor->playerId]);
        if ($row['controller_id'] !== $actor->controllerId || ($grant !== null && $grant['controller_id'] !== $actor->controllerId)) {
            throw new DomainException('A different or replaced controller cannot read this cached private response.');
        }

        return json_decode($row['response'], true, 64, JSON_THROW_ON_ERROR);
    }

    public function save(CommandEnvelope $command, AccessContext $actor, array $response): void
    {
        $this->unit->requireWrite();
        $this->sql->execute('INSERT INTO command_receipts (actor_id, target_id, command_id, fingerprint, response, controller_id)
            VALUES (?, ?, ?, ?, ?, ?)', [$actor->requirePlayer(), $command->target, $command->id->value, $command->fingerprint(),
            json_encode($response, JSON_THROW_ON_ERROR), $actor->controllerId]);
        if ($command->kind === CommandKind::Engine) {
            $this->sql->execute('INSERT INTO controller_grants (target_id, player_id, controller_id) VALUES (?, ?, ?)
                ON CONFLICT (target_id, player_id) DO UPDATE SET controller_id = EXCLUDED.controller_id',
                [$command->target, $actor->playerId, $actor->controllerId]);
        }
    }
}
