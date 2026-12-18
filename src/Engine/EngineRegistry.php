<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Policy\PolicyViolation;

final readonly class EngineRegistry
{
    private array $providers;

    public function __construct(EngineProvider ...$providers)
    {
        $indexed = [];
        foreach ($providers as $provider) {
            $key = $provider->describe()->id;
            if (isset($indexed[$key])) {
                throw new PolicyViolation('duplicate_engine', $key);
            }
            $indexed[$key] = $provider;
        }
        $this->providers = $indexed;
    }

    public function get(string $id): EngineProvider
    {
        return $this->providers[$id] ?? throw new PolicyViolation('unknown_engine', 'engines.'.$id);
    }

    public function descriptors(): array
    {
        return array_map(static fn (EngineProvider $provider): EngineDescriptor => $provider->describe(), $this->providers);
    }
}
