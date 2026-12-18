<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

final readonly class PropertyRule implements Rule
{
    public function __construct(private string $name, private ValueType $type)
    {
    }

    public function key(): string
    {
        return $this->name;
    }

    public function scope(): RuleScope
    {
        return RuleScope::Property;
    }

    public function validate(mixed $required, string $path): void
    {
        if (!$this->type->accepts($required)) {
            throw new PolicyViolation('invalid_requirement', $path);
        }
    }

    public function check(mixed $required, RuleContext $context): void
    {
        if ($context->spec !== null && ($context->spec->fields[$this->name] ?? null) !== $required) {
            throw new PolicyViolation('required_property', 'required.'.$this->name);
        }
    }
}
