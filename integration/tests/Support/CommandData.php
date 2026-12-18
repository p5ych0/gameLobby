<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Tests\Support;

use P5ych0\GameIntegration\Command\CommandEnvelope;
use P5ych0\GameIntegration\Command\CommandKind;
use P5ych0\GamePlayer\Identity\OperationId;

final readonly class CommandData
{
    public function encode(CommandEnvelope $command): array
    {
        return ['id' => $command->id->value, 'target' => $command->target, 'kind' => $command->kind->value,
            'roomRevision' => $command->roomRevision, 'itemRevision' => $command->itemRevision,
            'engineRevision' => $command->engineRevision, 'sessionId' => $command->sessionId, 'arguments' => $command->arguments];
    }

    public function decode(array $data): CommandEnvelope
    {
        return new CommandEnvelope(new OperationId($data['id']), $data['target'], CommandKind::from($data['kind']),
            $data['roomRevision'], $data['itemRevision'], $data['engineRevision'], $data['sessionId'], $data['arguments']);
    }
}
