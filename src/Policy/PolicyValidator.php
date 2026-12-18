<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

use P5ych0\GameLobby\Engine\EngineRegistry;
use P5ych0\GameLobby\Engine\ProfileDefinition;

final readonly class PolicyValidator
{
    public function __construct(private EngineRegistry $engines, private RuleRegistry $rules)
    {
    }

    public function validate(RoomPolicy $room): void
    {
        $this->rules->validate($room->required, 'required');
        foreach ($room->engines as $id => $policy) {
            $engine = $this->engines->get($id)->describe();
            foreach ($policy->profiles as $profileId => $profilePolicy) {
                $profile = $engine->profile($profileId);
                $required = $this->rules->merge($room->required, $policy->common->required, $profilePolicy->required);
                $this->profile($profile, $policy->common, $profilePolicy, $required);
            }
        }
    }

    private function profile(ProfileDefinition $profile, ProfilePolicy $common, ProfilePolicy $specific, array $required): void
    {
        $bindings = $this->rules->bindings($required);
        foreach (array_keys($common->constraints + $specific->constraints + $bindings) as $key) {
            if (!isset($profile->fields[$key])) {
                throw new PolicyViolation('unknown_field', 'fields.'.$key);
            }
        }
        foreach ($profile->fields as $key => $field) {
            $domain = (new SpecValidator($this->rules))->effective($field, $common, $specific);
            if (array_key_exists($key, $bindings) && !$domain->accepts($bindings[$key])) {
                throw new PolicyViolation('conflicting_requirement', 'required.'.$key);
            }
        }
    }
}
