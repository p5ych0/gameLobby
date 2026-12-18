<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests\Support;

use P5ych0\GameLobby\Engine\EngineCapabilities;
use P5ych0\GameLobby\Engine\EngineDescriptor;
use P5ych0\GameLobby\Engine\EngineInstance;
use P5ych0\GameLobby\Engine\FieldDefinition;
use P5ych0\GameLobby\Engine\ProfileDefinition;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Policy\Domain;
use P5ych0\GameLobby\Policy\FieldShape;
use P5ych0\GameLobby\Policy\Unit;
use P5ych0\GameLobby\Policy\ValueType;

/** Catalogue contract fixture, not an implementation of card-game rules. */
final class CardProvider extends FixtureProvider
{
    public function describe(): EngineDescriptor
    {
        return new EngineDescriptor('cards', 'Card engine fixture', new EngineCapabilities(true, true, true), $this->holdem(), $this->blackjack(), $this->preferans());
    }

    private function holdem(): ProfileDefinition
    {
        return new ProfileDefinition('holdem', ...[...$this->common(),
            new FieldDefinition('players', new Domain(ValueType::Integer, Unit::Players, 2, 10), FieldShape::Set, default: range(2, 10)),
            new FieldDefinition('buyInChips', new Domain(ValueType::Integer, Unit::WholeChips, 20, 100000), default: 600),
            new FieldDefinition('smallBlindChips', new Domain(ValueType::Integer, Unit::WholeChips, 1, 500), default: 5),
            new FieldDefinition('bigBlindChips', new Domain(ValueType::Integer, Unit::WholeChips, 2, 1000), default: 10)]);
    }

    private function blackjack(): ProfileDefinition
    {
        return new ProfileDefinition('blackjack', ...[...$this->common(),
            new FieldDefinition('players', new Domain(ValueType::Integer, Unit::Players, 1, 7), FieldShape::Set, default: range(1, 7)),
            new FieldDefinition('buyInChips', new Domain(ValueType::Integer, Unit::WholeChips, 20, 100000), default: 600),
            new FieldDefinition('baseBetChips', new Domain(ValueType::Integer, Unit::WholeChips, 1, 1000), FieldShape::Interval,
                default: ['min' => 10, 'max' => 100]),
            new FieldDefinition('bankPolicy', new Domain(ValueType::Text, values: ['first_come', 'reserve_minimum_for_pending_seats']), default: 'first_come')]);
    }

    private function preferans(): ProfileDefinition
    {
        return new ProfileDefinition('preferans-sochi', ...[...$this->common(),
            new FieldDefinition('players', new Domain(ValueType::Integer, Unit::Players, values: [2, 3, 4]), FieldShape::Set, default: [3])]);
    }

    private function common(): array
    {
        return [new FieldDefinition('dealer', new Domain(ValueType::Text, values: ['house', 'participant']), default: 'house'),
            new FieldDefinition('shuffle', new Domain(ValueType::Text, values: ['uniform', 'hindu']), default: 'uniform'),
            new FieldDefinition('cut', new Domain(ValueType::Boolean), default: false),
            new FieldDefinition('mode', new Domain(ValueType::Text, values: ['paid', 'score_only']), default: 'paid'),
            new FieldDefinition('asset', new Domain(ValueType::Text, values: ['CHIP']), required: false)];
    }

    public function restore(InstanceId $id): EngineInstance
    {
        return new CardInstance($this->store, $id);
    }
}
