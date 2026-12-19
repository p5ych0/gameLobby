<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

use InvalidArgumentException;

final readonly class CommandInput
{
    public function validate(CommandEnvelope $command): void
    {
        $required = match ($command->kind) {
            CommandKind::AddItem => ['itemId', 'instanceId', 'spec'],
            CommandKind::ConfigureItem => ['spec'],
            CommandKind::ConfigureRoom => ['policy'],
            CommandKind::Invite => ['id', 'playerId', 'expiresAt'],
            CommandKind::Revoke => ['id'],
            CommandKind::Engine => ['instanceId', 'action', 'arguments'],
            default => [],
        };
        $this->keys($command->arguments, $required);
        if (isset($command->arguments['spec'])) {
            $this->keys($command->arguments['spec'], ['engine', 'profile', 'fields']);
        }
    }

    private function keys(array $data, array $required): void
    {
        $actual = array_keys($data);
        sort($actual, SORT_STRING);
        sort($required, SORT_STRING);
        if ($actual !== $required) {
            throw new InvalidArgumentException('The command contains missing or unknown fields.');
        }
        foreach ($data as $field => $value) {
            $valid = match ($field) {
                'arguments', 'spec', 'fields', 'policy' => is_array($value),
                'expiresAt' => is_int($value),
                default => is_string($value),
            };
            if (!$valid) {
                throw new InvalidArgumentException('Invalid command field type for '.$field.'.');
            }
        }
    }
}
