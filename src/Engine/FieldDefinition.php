<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Policy\Domain;
use P5ych0\GameLobby\Policy\FieldShape;
use P5ych0\GameLobby\Policy\PolicyViolation;
use P5ych0\GameLobby\Support\ScalarData;

final readonly class FieldDefinition
{
    public mixed $default;

    public function __construct(public string $name, public Domain $domain, public FieldShape $shape = FieldShape::Scalar,
        public bool $required = true, mixed $default = null)
    {
        if ($name === '') {
            throw new PolicyViolation('empty_field', 'descriptor');
        }
        $this->default = ScalarData::copy(['value' => $default])['value'];
        if ($default !== null) {
            $this->validate($default, $domain, $name);
        }
    }

    public function validate(mixed $value, Domain $effective, string $path): mixed
    {
        if ($this->shape === FieldShape::Scalar || ($this->shape === FieldShape::ScalarOrInterval && !is_array($value))) {
            if (!$effective->accepts($value)) {
                throw new PolicyViolation('value_outside_policy', $path);
            }

            return $value;
        }
        if (in_array($this->shape, [FieldShape::Interval, FieldShape::ScalarOrInterval], true)) {
            if (!is_array($value) || count($value) !== 2 || !isset($value['min'], $value['max']) || !is_int($value['min'])
                || !is_int($value['max']) || $value['min'] > $value['max']) {
                throw new PolicyViolation('invalid_interval', $path);
            }
            $value = ['min' => $value['min'], 'max' => $value['max']];
            $this->requireContinuous($value, $effective, $path);
            $values = [$value['min'], $value['max']];
        } else {
            if (!is_array($value) || !array_is_list($value) || $value === []) {
                throw new PolicyViolation('invalid_set', $path);
            }
            $values = $value;
        }
        $seen = [];
        foreach ($values as $entry) {
            if (!$effective->accepts($entry) || ($this->shape === FieldShape::Set && in_array($entry, $seen, true))) {
                throw new PolicyViolation('value_outside_policy', $path);
            }
            $seen[] = $entry;
        }

        return $value;
    }

    public function defaultFor(Domain $effective): mixed
    {
        if (!$this->required && $this->default === null) {
            return null;
        }
        if ($this->shape === FieldShape::Set && is_array($this->default)) {
            return array_values(array_filter($this->default, $effective->accepts(...)));
        }
        if (in_array($this->shape, [FieldShape::Interval, FieldShape::ScalarOrInterval], true) && is_array($this->default)) {
            return ['min' => max($this->default['min'], $effective->minimum ?? PHP_INT_MIN),
                'max' => min($this->default['max'], $effective->maximum ?? PHP_INT_MAX)];
        }
        if ($effective->values !== null && count($effective->values) === 1) {
            return $effective->values[0];
        }
        if ($effective->minimum !== null && $effective->minimum === $effective->maximum) {
            return $effective->minimum;
        }

        return $this->default;
    }

    private function requireContinuous(array $value, Domain $effective, string $path): void
    {
        if ($effective->values === null) {
            return;
        }
        $length = $value['max'] - $value['min'] + 1;
        $allowed = array_filter($effective->values, static fn (mixed $entry): bool => $entry >= $value['min'] && $entry <= $value['max']);
        if (!is_int($length) || count($allowed) !== $length) {
            throw new PolicyViolation('non_continuous_interval', $path);
        }
    }
}
