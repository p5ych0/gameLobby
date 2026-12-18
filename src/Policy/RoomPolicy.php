<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

use P5ych0\GameLobby\Catalog\Visibility;
use P5ych0\GameLobby\Support\ScalarData;

final readonly class RoomPolicy
{
    public array $engines;
    public array $required;

    public function __construct(public string $id, public Visibility $visibility, public Bounds $quota, array $engines, array $required = [])
    {
        $minima = 0;
        $maxima = 0;
        $copy = [];
        foreach ($engines as $key => $engine) {
            if (!is_string($key) || !$engine instanceof EnginePolicy) {
                throw new PolicyViolation('invalid_engine', 'engines');
            }
            if ($engine->quota->minimum > $quota->maximum - $minima) {
                throw new PolicyViolation('unreachable_minimum', 'engines.'.$key);
            }
            $minima += $engine->quota->minimum;
            $maxima += min($engine->quota->maximum, $quota->maximum - $maxima);
            $copy[$key] = $engine;
        }
        if ($quota->maximum < 1 || $maxima < $quota->minimum || $copy === []) {
            throw new PolicyViolation('unreachable_quota', 'items');
        }
        $this->engines = $copy;
        $this->required = ScalarData::copy($required);
    }

    public function engine(string $id): EnginePolicy
    {
        return $this->engines[$id] ?? throw new PolicyViolation('engine_not_allowed', 'engines.'.$id);
    }

    public function toArray(): array
    {
        return ['id' => $this->id, 'visibility' => $this->visibility->value, 'quota' => $this->quota->toArray(),
            'engines' => array_map(static fn (EnginePolicy $policy): array => $policy->toArray(), $this->engines), 'required' => $this->required];
    }

    public static function fromArray(array $data): self
    {
        return new self($data['id'], Visibility::from($data['visibility']), new Bounds($data['quota']['min'], $data['quota']['max']),
            array_map(static fn (array $engine): EnginePolicy => EnginePolicy::fromArray($engine), $data['engines']), $data['required']);
    }
}
