<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

final readonly class EnginePolicy
{
    public array $profiles;

    public function __construct(public Bounds $quota, public ProfilePolicy $common, array $profiles)
    {
        $copy = [];
        foreach ($profiles as $id => $profile) {
            if (!is_string($id) || !$profile instanceof ProfilePolicy) {
                throw new PolicyViolation('invalid_profile', 'profiles');
            }
            $copy[$id] = $profile;
        }
        if ($copy === []) {
            throw new PolicyViolation('missing_profiles', 'profiles');
        }
        $this->profiles = $copy;
    }

    public function toArray(): array
    {
        return ['quota' => $this->quota->toArray(), 'common' => $this->common->toArray(),
            'profiles' => array_map(static fn (ProfilePolicy $profile): array => $profile->toArray(), $this->profiles)];
    }

    public static function fromArray(array $data): self
    {
        return new self(new Bounds($data['quota']['min'], $data['quota']['max']), ProfilePolicy::fromArray($data['common']),
            array_map(static fn (array $profile): ProfilePolicy => ProfilePolicy::fromArray($profile), $data['profiles']));
    }
}
