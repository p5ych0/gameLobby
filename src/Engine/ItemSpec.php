<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Support\ScalarData;

final readonly class ItemSpec
{
    public array $fields;

    public function __construct(public string $engineId, public string $profileId, array $fields)
    {
        $this->fields = ScalarData::copy($fields);
    }

    public function toArray(): array
    {
        return ['engine' => $this->engineId, 'profile' => $this->profileId, 'fields' => $this->fields];
    }

    public static function fromArray(array $data): self
    {
        return new self($data['engine'], $data['profile'], $data['fields']);
    }
}
