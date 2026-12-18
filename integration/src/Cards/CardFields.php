<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use P5ych0\CardGames\Game\GameDefinition;
use P5ych0\CardGames\Input\Field;
use P5ych0\CardGames\Input\InputType;
use P5ych0\GameLobby\Engine\FieldDefinition;
use P5ych0\GameLobby\Policy\Domain;
use P5ych0\GameLobby\Policy\FieldShape;
use P5ych0\GameLobby\Policy\Unit;
use P5ych0\GameLobby\Policy\ValueType;

final readonly class CardFields
{
    public function publicName(string $name): string
    {
        return match ($name) {
            'stack' => 'buyInChips', 'small-blind' => 'smallBlindChips', 'big-blind' => 'bigBlindChips',
            'bank-policy' => 'bankPolicy', 'bank' => 'bankChips',
            default => $name,
        };
    }

    public function fields(GameDefinition $definition, array $defaults = []): array
    {
        $fields = [];
        foreach ($definition->options->fields as $name => $field) {
            if (!in_array($name, ['min-bet', 'max-bet'], true)) {
                $shape = $name === 'stack' && $definition->identity->id === 'holdem' ? FieldShape::ScalarOrInterval : null;
                $fields[] = $this->field($field, $defaults, $shape);
            }
        }
        if (isset($definition->options->fields['min-bet'])) {
            $minimum = $definition->options->fields['min-bet'];
            $maximum = $definition->options->fields['max-bet'];
            $fields[] = new FieldDefinition('baseBetChips', new Domain(ValueType::Integer, Unit::WholeChips,
                $minimum->minimum, $maximum->maximum), FieldShape::Interval, default: ['min' => $minimum->default, 'max' => $maximum->default]);
        }

        return $fields;
    }

    private function field(Field $field, array $defaults, ?FieldShape $shape = null): FieldDefinition
    {
        $type = match ($field->type) {
            InputType::Integer => ValueType::Integer,
            InputType::Boolean => ValueType::Boolean,
            default => ValueType::Text,
        };
        $unit = in_array($field->name, ['stack', 'small-blind', 'big-blind', 'ante', 'bank'], true) ? Unit::WholeChips : Unit::Plain;
        $minimum = $type === ValueType::Integer ? ($field->minimum ?? PHP_INT_MIN) : null;
        $maximum = $type === ValueType::Integer ? ($field->maximum ?? PHP_INT_MAX) : null;
        $choices = $field->choices === [] ? null : array_map('strval', array_keys($field->choices));

        return new FieldDefinition($this->publicName($field->name), new Domain($type, $unit, $minimum, $maximum, $choices),
            $shape ?? ($field->type === InputType::Choices ? FieldShape::Set : FieldShape::Scalar), $field->required,
            $defaults[$field->name] ?? $field->default);
    }

    public function options(GameDefinition $definition, array $fields): array
    {
        $options = [];
        foreach ($definition->options->fields as $name => $field) {
            if ($name === 'stack') {
                continue;
            }
            if ($name === 'min-bet' || $name === 'max-bet') {
                $options[$name] = $fields['baseBetChips'][$name === 'min-bet' ? 'min' : 'max'];
            } elseif (array_key_exists($this->publicName($name), $fields)) {
                $options[$name] = $fields[$this->publicName($name)];
            }
        }

        return $options;
    }
}
