<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Support\ScalarData;

final readonly class ValidatedSpec
{
    public array $requirements;

    public function __construct(public ItemSpec $spec, array $requirements, public ?string $ownerId = null)
    {
        $this->requirements = ScalarData::copy($requirements);
    }

    public function withOwner(string $owner): self
    {
        return new self($this->spec, $this->requirements, $owner);
    }

    public function toArray(): array
    {
        return ['spec' => $this->spec->toArray(), 'required' => $this->requirements, 'owner' => $this->ownerId];
    }

    public static function fromArray(array $data): self
    {
        return new self(ItemSpec::fromArray($data['spec']), $data['required'], $data['owner']);
    }
}
