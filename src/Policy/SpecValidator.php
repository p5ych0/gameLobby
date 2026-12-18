<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

use P5ych0\GameLobby\Engine\EngineDescriptor;
use P5ych0\GameLobby\Engine\FieldDefinition;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Engine\ValidatedSpec;

final readonly class SpecValidator
{
    public function __construct(private RuleRegistry $rules)
    {
    }

    public function validate(EngineDescriptor $engine, ItemSpec $spec, RoomPolicy $room): ValidatedSpec
    {
        if ($spec->engineId !== $engine->id) {
            throw new PolicyViolation('engine_mismatch', 'engine');
        }
        $profile = $engine->profile($spec->profileId);
        $policy = $room->engine($engine->id);
        $constraints = $policy->profiles[$spec->profileId] ?? throw new PolicyViolation('profile_not_allowed', 'profile');
        $required = $this->rules->merge($room->required, $policy->common->required, $constraints->required);
        $bindings = $this->rules->bindings($required);
        $this->requireKnownFields($profile->fields, $spec->fields, $policy->common->constraints, $constraints->constraints, $bindings);
        $fields = [];
        foreach ($profile->fields as $key => $field) {
            $domain = $this->effective($field, $policy->common, $constraints);
            $value = array_key_exists($key, $spec->fields) ? $spec->fields[$key] : ($bindings[$key] ?? $field->defaultFor($domain));
            if (array_key_exists($key, $bindings) && $value !== $bindings[$key]) {
                throw new PolicyViolation('conflicting_requirement', 'fields.'.$key);
            }
            if ($value !== null || $field->required || array_key_exists($key, $spec->fields)) {
                $fields[$key] = $field->validate($value, $domain, 'fields.'.$key);
            }
        }

        return new ValidatedSpec(new ItemSpec($engine->id, $spec->profileId, $fields), $required);
    }

    public function effective(FieldDefinition $field, ProfilePolicy ...$policies): Domain
    {
        $domain = $field->domain;
        foreach ($policies as $policy) {
            if (isset($policy->constraints[$field->name])) {
                $domain = $domain->intersect($policy->constraints[$field->name], 'fields.'.$field->name);
            }
        }

        return $domain;
    }

    private function requireKnownFields(array $definitions, array ...$groups): void
    {
        foreach ($groups as $group) {
            foreach (array_keys($group) as $key) {
                if (!isset($definitions[$key])) {
                    throw new PolicyViolation('unknown_field', 'fields.'.$key);
                }
            }
        }
    }
}
