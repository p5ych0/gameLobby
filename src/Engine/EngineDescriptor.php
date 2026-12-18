<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Policy\PolicyViolation;

final readonly class EngineDescriptor
{
    public array $profiles;

    public function __construct(public string $id, public string $label, public EngineCapabilities $capabilities, ProfileDefinition ...$profiles)
    {
        if ($id === '' || $profiles === []) {
            throw new PolicyViolation('invalid_engine', 'engine');
        }
        $indexed = [];
        foreach ($profiles as $profile) {
            if (isset($indexed[$profile->id])) {
                throw new PolicyViolation('duplicate_profile', $profile->id);
            }
            $indexed[$profile->id] = $profile;
        }
        $this->profiles = $indexed;
    }

    public function profile(string $id): ProfileDefinition
    {
        return $this->profiles[$id] ?? throw new PolicyViolation('unknown_profile', 'profile');
    }
}
