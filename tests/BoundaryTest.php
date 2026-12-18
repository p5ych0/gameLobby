<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use InvalidArgumentException;
use P5ych0\GameLobby\Catalog\ItemFilter;
use P5ych0\GameLobby\Engine\FieldDefinition;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Engine\ProfileDefinition;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\Domain;
use P5ych0\GameLobby\Policy\FieldShape;
use P5ych0\GameLobby\Policy\Unit;
use P5ych0\GameLobby\Policy\ValueType;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;
use P5ych0\GameLobby\Tests\Support\LobbyTestCase;
use stdClass;

final class BoundaryTest extends LobbyTestCase
{
    public function testScalarOrIntervalUsesOneTypedPolicyWithoutClampingExplicitInput(): void
    {
        $domain = new Domain(ValueType::Integer, Unit::WholeChips, 400, 1000);
        $field = new FieldDefinition('buyIn', $domain, FieldShape::ScalarOrInterval, default: 600);
        self::assertSame(600, $field->validate(600, $domain, 'buyIn'));
        self::assertSame(['min' => 400, 'max' => 1000], $field->validate(['max' => 1000, 'min' => 400], $domain, 'buyIn'));
        $this->reject(fn (): mixed => $field->validate(399, $domain, 'buyIn'), 'value_outside_policy');
        $this->reject(fn (): mixed => $field->validate(['min' => 400, 'max' => 1001], $domain, 'buyIn'), 'value_outside_policy');
        $this->reject(fn (): mixed => $field->validate(['min' => 400, 'max' => 1000, 'extra' => 1], $domain, 'buyIn'), 'invalid_interval');
        $holes = new Domain(ValueType::Integer, Unit::WholeChips, values: [400, 1000]);
        $this->reject(fn (): mixed => $field->validate(['min' => 400, 'max' => 1000], $holes, 'buyIn'), 'non_continuous_interval');
    }

    public function testIntervalCannotBridgeHolesInADiscreteAllowedSet(): void
    {
        $base = new Domain(ValueType::Integer, Unit::WholeChips, 1, 100);
        $field = new FieldDefinition('baseBet', $base, FieldShape::Interval);
        $limited = new Domain(ValueType::Integer, Unit::WholeChips, values: [2, 4]);
        $this->reject(fn (): mixed => $field->validate(['min' => 2, 'max' => 4], $limited, 'baseBet'), 'non_continuous_interval');
        self::assertSame(['min' => 2, 'max' => 4], $field->validate(['max' => 4, 'min' => 2], $base, 'baseBet'));
        $this->reject(fn (): mixed => $field->validate(['min' => 4, 'max' => 2], $base, 'baseBet'), 'invalid_interval');
        $this->reject(fn (): mixed => new ProfileDefinition('duplicate', $field, $field), 'duplicate_field');
        $this->reject(fn (): mixed => new FieldDefinition('', $base), 'empty_field');
    }

    public function testPolicyInputRejectsMalformedContainersWithoutPhpWarnings(): void
    {
        $s = new LobbyScenario();
        $this->reject(fn (): mixed => $s->app->policies->parse([]), 'invalid_quota');
        $input = ['id' => 'bad', 'visibility' => 'public', 'minItems' => 0, 'maxItems' => 1, 'engines' => ['slot' => 1]];
        $this->reject(fn (): mixed => $s->app->policies->parse($input), 'invalid_engine');
        $input['engines'] = ['slot' => ['minItems' => 0, 'maxItems' => 1, 'profiles' => []]];
        $this->reject(fn (): mixed => $s->app->policies->parse($input), 'invalid_profiles');
        $input['engines']['slot']['profiles'] = ['classic' => []];
        $input['required'] = true;
        $this->reject(fn (): mixed => $s->app->policies->parse($input), 'invalid_requirements');
        $input['required'] = [];
        $input['engines']['slot']['unknown'] = 5;
        $this->reject(fn (): mixed => $s->app->policies->parse($input), 'unknown_field');
    }

    public function testSpecificationsDetachReferencesAndRejectObjects(): void
    {
        $amount = 600;
        $spec = new ItemSpec('cards', 'holdem', ['buyInChips' => &$amount]);
        $amount = 1;
        self::assertSame(600, $spec->fields['buyInChips']);
        $this->expectException(InvalidArgumentException::class);
        new ItemSpec('cards', 'holdem', ['hidden' => new stdClass()]);
    }

    public function testExternalIdentifiersAcceptNumericStringsAndRejectControls(): void
    {
        self::assertSame('42', (new RoomId('42'))->value);
        self::assertSame('550e8400-e29b-41d4-a716-446655440000', (new RoomId('550e8400-e29b-41d4-a716-446655440000'))->value);
        $this->expectException(InvalidArgumentException::class);
        new RoomId("invalid\nroom");
    }

    public function testSearchCannotAssumeImplicitEntryUnits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ItemFilter(entryAmount: 600);
    }
}
