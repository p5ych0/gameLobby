<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

final readonly class RuleRegistry
{
    private array $rules;

    public function __construct(Rule ...$rules)
    {
        $indexed = [];
        foreach ($rules as $rule) {
            if (isset($indexed[$rule->key()])) {
                throw new PolicyViolation('duplicate_rule', $rule->key());
            }
            $indexed[$rule->key()] = $rule;
        }
        $this->rules = $indexed;
    }

    public static function standard(Rule ...$additional): self
    {
        return new self(new ProfileActiveRule(), new PropertyRule('asset', ValueType::Text),
            new PropertyRule('dealer', ValueType::Text), new PropertyRule('shuffle', ValueType::Text),
            new PropertyRule('cut', ValueType::Boolean), new PropertyRule('bankPolicy', ValueType::Text),
            new PropertyRule('mode', ValueType::Text), ...$additional);
    }

    public function validate(array $requirements, string $path): void
    {
        foreach ($requirements as $key => $value) {
            $rule = $this->rules[$key] ?? throw new PolicyViolation('unknown_requirement', $path.'.'.$key);
            $rule->validate($value, $path.'.'.$key);
        }
    }

    public function bindings(array $requirements): array
    {
        $this->validate($requirements, 'required');

        return array_filter($requirements, fn (string $key): bool => $this->rules[$key]->scope() === RuleScope::Property, ARRAY_FILTER_USE_KEY);
    }

    public function check(array $requirements, RuleContext $context): void
    {
        $this->validate($requirements, 'required');
        foreach ($requirements as $key => $value) {
            $this->rules[$key]->check($value, $context);
        }
    }

    public function merge(array ...$groups): array
    {
        $combined = [];
        foreach ($groups as $group) {
            $this->validate($group, 'required');
            foreach ($group as $key => $value) {
                if (array_key_exists($key, $combined) && $combined[$key] !== $value) {
                    throw new PolicyViolation('conflicting_requirement', 'required.'.$key);
                }
                $combined[$key] = $value;
            }
        }

        return $combined;
    }
}
