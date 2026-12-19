<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

use P5ych0\GameLobby\Catalog\Visibility;
use P5ych0\GameLobby\Engine\EngineDescriptor;
use P5ych0\GameLobby\Engine\EngineRegistry;
use P5ych0\GameLobby\Engine\ProfileDefinition;

/** Parses public policy input using registered field metadata, not game-specific names. */
final readonly class PolicyParser
{
    public function __construct(private EngineRegistry $engines, private RuleRegistry $rules)
    {
    }

    public function parse(array $data): RoomPolicy
    {
        $this->keys($data, ['id', 'visibility', 'minItems', 'maxItems', 'required', 'engines'], 'policy');
        $this->header($data);
        $engines = [];
        foreach ($data['engines'] as $key => $settings) {
            if (!is_string($key) || !is_array($settings)) {
                throw new PolicyViolation('invalid_engine', 'engines');
            }
            $engines[$key] = $this->engine($this->engines->get($key)->describe(), $settings);
        }
        $required = $this->requirements($data['required'] ?? []);

        return new RoomPolicy($data['id'], Visibility::from($data['visibility']),
            new Bounds($data['minItems'], $data['maxItems']), $engines, $required);
    }

    private function engine(EngineDescriptor $descriptor, array $data): EnginePolicy
    {
        $this->quota($data, 'engines.'.$descriptor->id);
        if (isset($data['profiles']) && (!is_array($data['profiles']) || $data['profiles'] === [])) {
            throw new PolicyViolation('invalid_profiles', 'engines.'.$descriptor->id.'.profiles');
        }
        $common = array_diff_key($data, array_flip(['minItems', 'maxItems', 'profiles']));
        $profiles = [];
        foreach ($data['profiles'] ?? array_fill_keys(array_keys($descriptor->profiles), []) as $id => $settings) {
            if (!is_string($id) || !is_array($settings)) {
                throw new PolicyViolation('invalid_profile', 'profiles');
            }
            $definition = $descriptor->profile($id);
            $profiles[$id] = $this->profile($definition, $settings);
            $this->profile($definition, $common);
        }
        $first = $descriptor->profile(array_key_first($profiles) ?? '');

        return new EnginePolicy(new Bounds($data['minItems'], $data['maxItems']), $this->profile($first, $common), $profiles);
    }

    private function profile(ProfileDefinition $profile, array $data): ProfilePolicy
    {
        $this->keys($data, ['required', ...array_keys($profile->fields)], 'profiles.'.$profile->id);
        $constraints = [];
        foreach ($data as $name => $value) {
            if ($name === 'required') {
                continue;
            }
            $base = $profile->fields[$name]->domain;
            $constraints[$name] = $this->constraint($base, $value, 'fields.'.$name);
            $base->intersect($constraints[$name], 'fields.'.$name);
        }
        $required = $this->requirements($data['required'] ?? []);

        return new ProfilePolicy($constraints, $required);
    }

    private function constraint(Domain $base, mixed $value, string $path): Domain
    {
        if (!is_array($value)) {
            return new Domain($base->type, $base->unit, values: [$value]);
        }
        if (array_is_list($value)) {
            return new Domain($base->type, $base->unit, values: $value);
        }
        $this->keys($value, ['min', 'max', 'unit'], $path);
        $unit = $base->unit;
        if (array_key_exists('unit', $value)) {
            $unit = is_string($value['unit']) ? Unit::tryFrom($value['unit']) : null;
            if ($unit === null) {
                throw new PolicyViolation('invalid_unit', $path);
            }
        }
        if (!is_int($value['min'] ?? null) || !is_int($value['max'] ?? null)) {
            throw new PolicyViolation('invalid_range', $path);
        }

        return new Domain($base->type, $unit, $value['min'], $value['max']);
    }

    private function keys(array $data, array $known, string $path): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $known, true)) {
                throw new PolicyViolation('unknown_field', $path.'.'.$key);
            }
        }
    }

    private function requirements(mixed $value): array
    {
        if (!is_array($value)) {
            throw new PolicyViolation('invalid_requirements', 'required');
        }
        $this->rules->validate($value, 'required');

        return $value;
    }

    private function quota(array $data, string $path): void
    {
        if (!isset($data['minItems'], $data['maxItems']) || !is_int($data['minItems']) || !is_int($data['maxItems'])) {
            throw new PolicyViolation('invalid_quota', $path);
        }
    }

    private function header(array $data): void
    {
        $this->quota($data, 'items');
        if (!isset($data['id'], $data['visibility'], $data['engines']) || !is_string($data['id']) || $data['id'] === ''
            || !in_array($data['visibility'], ['public', 'private'], true) || !is_array($data['engines'])) {
            throw new PolicyViolation('invalid_policy', 'policy');
        }
    }
}
