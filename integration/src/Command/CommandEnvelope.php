<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

use InvalidArgumentException;
use P5ych0\GamePlayer\Identity\OperationId;
use P5ych0\GamePlayer\Support\ScalarData;
use SensitiveParameter;

final readonly class CommandEnvelope
{
    public array $arguments;

    public function __construct(public OperationId $id, public string $target, public CommandKind $kind,
        public ?int $roomRevision = null, public ?int $itemRevision = null, public ?int $engineRevision = null,
        public ?string $sessionId = null, #[SensitiveParameter] array $arguments = [])
    {
        new OperationId($target);
        if ($sessionId !== null) {
            new OperationId($sessionId);
        }
        foreach ([$roomRevision, $itemRevision, $engineRevision] as $revision) {
            if ($revision !== null && $revision < 0) {
                throw new InvalidArgumentException('Expected revisions cannot be negative.');
            }
        }
        if (($kind->itemTarget() && $itemRevision === null) || ($kind !== CommandKind::Engine && $roomRevision === null)
            || ($kind === CommandKind::Engine && $engineRevision === null)) {
            throw new InvalidArgumentException('The command is missing its expected revisions.');
        }
        $this->arguments = $this->canonical(ScalarData::copy($arguments));
    }

    private function canonical(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->canonical($value);
            }
        }
        if (!array_is_list($data)) {
            ksort($data, SORT_STRING);
        }

        return $data;
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([$this->target, $this->kind->value, $this->roomRevision, $this->itemRevision,
            $this->engineRevision, $this->sessionId, $this->arguments], JSON_THROW_ON_ERROR));
    }
}
