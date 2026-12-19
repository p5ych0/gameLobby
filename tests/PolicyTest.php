<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests;

use P5ych0\GameLobby\Catalog\Visibility;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Identity\RoomId;
use P5ych0\GameLobby\Policy\Bounds;
use P5ych0\GameLobby\Policy\Domain;
use P5ych0\GameLobby\Policy\PolicyValidator;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Policy\SpecValidator;
use P5ych0\GameLobby\Policy\Unit;
use P5ych0\GameLobby\Policy\ValueType;
use P5ych0\GameLobby\Tests\Support\LobbyScenario;
use P5ych0\GameLobby\Tests\Support\LobbyTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class PolicyTest extends LobbyTestCase
{
    public function testFieldIdentityAndInclusiveLimitsStayIndependent(): void
    {
        $s = new LobbyScenario();
        $first = $s->add('holdem');
        $second = $s->add('blackjack', profile: 'blackjack');
        self::assertSame(range(2, 6), $first->spec->fields['players']);
        self::assertSame(600, $first->spec->fields['buyInChips']);
        self::assertSame(10, $first->spec->fields['bigBlindChips']);
        self::assertArrayNotHasKey('baseBetChips', $first->spec->fields);
        self::assertSame(500, $second->spec->fields['buyInChips']);
        self::assertSame(['min' => 10, 'max' => 100], $second->spec->fields['baseBetChips']);
        self::assertSame('reserve_minimum_for_pending_seats', $second->spec->fields['bankPolicy']);
        $validator = new SpecValidator($s->rules);
        foreach ([400, 1000] as $amount) {
            $valid = $validator->validate($s->cards->describe(), new ItemSpec('cards', 'holdem', ['buyInChips' => $amount]), $s->policy('mixed'));
            self::assertSame($amount, $valid->spec->fields['buyInChips']);
        }
    }

    #[DataProvider('invalidFields')]
    public function testExplicitInvalidFieldsNeverGetSilentlyCorrected(array $fields, string $reason): void
    {
        $s = new LobbyScenario();
        $this->reject(fn (): mixed => $s->add('invalid', fields: $fields), $reason);
        self::assertSame(0, $s->app->views->room(new RoomId('mixed'), $s->owner)->itemCount);
    }

    public static function invalidFields(): array
    {
        return [
            'below inclusive entry' => [['buyInChips' => 399], 'value_outside_policy'],
            'above inclusive entry' => [['buyInChips' => 1001], 'value_outside_policy'],
            'fraction' => [['buyInChips' => 600.5], 'value_outside_policy'],
            'null' => [['buyInChips' => null], 'value_outside_policy'],
            'forced shuffle' => [['shuffle' => 'hindu'], 'conflicting_requirement'],
            'forced dealer' => [['dealer' => 'participant'], 'conflicting_requirement'],
            'forced cut' => [['cut' => true], 'conflicting_requirement'],
            'wrong field' => [['baseBetChips' => 10], 'unknown_field'],
            'seventh player' => [['players' => [2, 7]], 'value_outside_policy'],
            'duplicate player count' => [['players' => [2, 2]], 'value_outside_policy'],
            'empty set' => [['players' => []], 'invalid_set'],
            'not a set' => [['players' => 3], 'invalid_set'],
        ];
    }

    #[DataProvider('invalidPolicies')]
    public function testInvalidPoliciesAreRejectedBeforeAnyRoomWrite(array $changes, string $reason): void
    {
        $s = new LobbyScenario();
        $data = json_decode(file_get_contents(__DIR__.'/../examples/mixed.json'), true, 64, JSON_THROW_ON_ERROR);
        $data = array_replace_recursive($data, $changes);
        $this->reject(function () use ($s, $data): void {
            $policy = $s->app->policies->parse($data);
            (new PolicyValidator($s->registry, $s->rules))->validate($policy);
        }, $reason);
    }

    public static function invalidPolicies(): array
    {
        return [
            'negative minimum' => [['minItems' => -1], 'invalid_quota'],
            'zero room capacity' => [['maxItems' => 0], 'invalid_quota'],
            'unknown unit' => [['engines' => ['slot' => ['baseBetChips' => ['unit' => 'credits']]]], 'invalid_unit'],
            'non-string unit' => [['engines' => ['slot' => ['baseBetChips' => ['unit' => 1]]]], 'invalid_unit'],
            'explicit null unit' => [['engines' => ['slot' => ['baseBetChips' => ['unit' => null]]]], 'invalid_unit'],
            'string minimum' => [['engines' => ['slot' => ['baseBetChips' => ['min' => '1']]]], 'invalid_range'],
            'boolean maximum' => [['engines' => ['slot' => ['baseBetChips' => ['max' => true]]]], 'invalid_range'],
            'unreachable engine minimum' => [['engines' => ['cards' => ['minItems' => 5, 'maxItems' => 5]]], 'unreachable_minimum'],
            'unreachable room minimum' => [['minItems' => 6, 'maxItems' => 6], 'unreachable_quota'],
            'unknown required rule' => [['required' => ['luck' => true]], 'unknown_requirement'],
            'required type' => [['required' => ['profileActive' => 'yes']], 'invalid_requirement'],
            'conflicting rule' => [['required' => ['shuffle' => 'hindu']], 'conflicting_requirement'],
            'unknown engine' => [['engines' => ['chess' => ['minItems' => 0, 'maxItems' => 1]]], 'unknown_engine'],
            'unknown profile' => [['engines' => ['cards' => ['profiles' => ['unknown' => []]]]], 'unknown_profile'],
            'mixed units' => [['engines' => ['cards' => ['profiles' => ['holdem' => ['buyInChips' => ['unit' => 'half_chips']]]]]], 'incompatible_units_or_type'],
            'empty intersection' => [['engines' => ['cards' => ['profiles' => ['holdem' => ['players' => ['min' => 11, 'max' => 12]]]]]], 'empty_intersection'],
        ];
    }

    public function testTypedDomainIntersectionDoesNotCoerceValues(): void
    {
        $set = new Domain(ValueType::Integer, Unit::Players, values: [2, 4, 6]);
        $range = new Domain(ValueType::Integer, Unit::Players, 3, 5);
        self::assertSame([4], $set->intersect($range, 'players')->values);
        self::assertFalse($set->accepts('2'));
        $this->reject(fn (): mixed => $set->intersect(new Domain(ValueType::Integer, Unit::WholeChips, 2, 4), 'players'), 'incompatible_units_or_type');
        $this->reject(fn (): mixed => new Domain(ValueType::Integer, values: [1, 1]), 'duplicate_value');
        $this->reject(fn (): mixed => new Domain(ValueType::Integer,  minimum: 3, maximum: 2), 'invalid_range');
        $this->reject(fn (): mixed => new Domain(ValueType::Integer, values: ['1']), 'invalid_value');
        $this->reject(fn (): mixed => new RoomPolicy('empty', Visibility::Public, new Bounds(0, 1), []), 'unreachable_quota');
    }
}
