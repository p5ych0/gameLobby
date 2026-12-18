<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

use P5ych0\GameLobby\Support\ScalarData;

final readonly class ProfilePolicy
{
    public array $constraints;
    public array $required;

    public function __construct(array $constraints = [], array $required = [])
    {
        $copy = [];
        foreach ($constraints as $key => $domain) {
            if (!is_string($key) || !$domain instanceof Domain) {
                throw new PolicyViolation('invalid_constraint', 'profiles');
            }
            $copy[$key] = $domain;
        }
        $this->constraints = $copy;
        $this->required = ScalarData::copy($required);
    }

    public function toArray(): array
    {
        return ['constraints' => array_map(static fn (Domain $domain): array => $domain->toArray(), $this->constraints), 'required' => $this->required];
    }

    public static function fromArray(array $data): self
    {
        return new self(array_map(static fn (array $domain): Domain => Domain::fromArray($domain), $data['constraints']), $data['required']);
    }
}
