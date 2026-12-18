<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

/** An inclusive range or a strictly typed discrete set, never an implicit conversion. */
final readonly class Domain
{
    public ?array $values;

    public function __construct(public ValueType $type, public Unit $unit = Unit::Plain,
        public ?int $minimum = null, public ?int $maximum = null, ?array $values = null)
    {
        if (($minimum !== null || $maximum !== null) && ($type !== ValueType::Integer || $minimum === null || $maximum === null || $minimum > $maximum)) {
            throw new PolicyViolation('invalid_range', 'domain');
        }
        if ($values === []) {
            throw new PolicyViolation('empty_intersection', 'domain');
        }
        $copy = [];
        foreach ($values ?? [] as $value) {
            if (!$type->accepts($value) || ($minimum !== null && ($value < $minimum || $value > $maximum))) {
                throw new PolicyViolation('invalid_value', 'domain');
            }
            if (in_array($value, $copy, true)) {
                throw new PolicyViolation('duplicate_value', 'domain');
            }
            $copy[] = $value;
        }
        $this->values = $values === null ? null : $copy;
    }

    public function accepts(mixed $value): bool
    {
        return $this->type->accepts($value)
            && ($this->minimum === null || ($value >= $this->minimum && $value <= $this->maximum))
            && ($this->values === null || in_array($value, $this->values, true));
    }

    public function intersect(self $other, string $path): self
    {
        if ($other->type !== $this->type || $other->unit !== $this->unit) {
            throw new PolicyViolation('incompatible_units_or_type', $path);
        }
        $minimum = $this->minimum === null ? $other->minimum : ($other->minimum === null ? $this->minimum : max($this->minimum, $other->minimum));
        $maximum = $this->maximum === null ? $other->maximum : ($other->maximum === null ? $this->maximum : min($this->maximum, $other->maximum));
        $values = $this->values ?? $other->values;
        if ($values !== null) {
            $values = array_values(array_filter($values, fn (mixed $value): bool => $this->accepts($value) && $other->accepts($value)));
        }
        if (($minimum !== null && $minimum > $maximum) || $values === []) {
            throw new PolicyViolation('empty_intersection', $path);
        }

        return new self($this->type, $this->unit, $minimum, $maximum, $values);
    }

    public function toArray(): array
    {
        return ['type' => $this->type->value, 'unit' => $this->unit->value, 'min' => $this->minimum,
            'max' => $this->maximum, 'values' => $this->values];
    }

    public static function fromArray(array $data): self
    {
        return new self(ValueType::from($data['type']), Unit::from($data['unit']), $data['min'], $data['max'], $data['values']);
    }
}
