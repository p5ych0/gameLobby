<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Engine;

use P5ych0\GameLobby\Policy\PolicyViolation;

final readonly class ProfileDefinition
{
    public array $fields;

    public function __construct(public string $id, FieldDefinition ...$fields)
    {
        $indexed = [];
        foreach ($fields as $field) {
            if (isset($indexed[$field->name])) {
                throw new PolicyViolation('duplicate_field', $field->name);
            }
            $indexed[$field->name] = $field;
        }
        $this->fields = $indexed;
    }
}
