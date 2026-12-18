<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use P5ych0\CardGames\Game\GameDefinition;
use P5ych0\CardGames\Runtime\TableRegistryFactory;
use P5ych0\GameLobby\Engine\EngineCapabilities;
use P5ych0\GameLobby\Engine\EngineDescriptor;
use P5ych0\GameLobby\Engine\FieldDefinition;
use P5ych0\GameLobby\Engine\ProfileDefinition;
use P5ych0\GameLobby\Policy\Domain;
use P5ych0\GameLobby\Policy\FieldShape;
use P5ych0\GameLobby\Policy\Unit;
use P5ych0\GameLobby\Policy\ValueType;

final readonly class CardSchema
{
    public function __construct(private TableRegistryFactory $registries, private CardFields $mapping = new CardFields())
    {
    }

    public function definition(string $profile): GameDefinition
    {
        return $this->registries->create($profile, ['uniform'], false, false)->definition($profile);
    }

    public function describe(): EngineDescriptor
    {
        $profiles = [];
        foreach (['holdem', 'blackjack', 'ochko', 'preferans-sochi', 'preferans-leningrad', 'durak', 'durak-transfer', 'trainer'] as $id) {
            $profiles[] = $this->profile($id);
        }

        return new EngineDescriptor('cards', 'CardGames', new EngineCapabilities(true, true, true), ...$profiles);
    }

    private function profile(string $id): ProfileDefinition
    {
        $definition = $this->definition($id);
        $limits = $definition->players;
        $counts = $limits->allowed ?? range($limits->minimum, $limits->maximum);
        $chipGame = isset($definition->options->fields['stack']);
        $modes = $chipGame ? ['profile_reserved', 'practice'] : ['score_only'];
        $fields = [new FieldDefinition('players', new Domain(ValueType::Integer, Unit::Players, values: $counts), FieldShape::Set, default: $counts),
            new FieldDefinition('mode', new Domain(ValueType::Text, values: $modes), default: $modes[0]),
            ...$this->mapping->fields($definition, $chipGame ? $this->registries->required($id, true) : [])];
        if ($chipGame) {
            $fields[] = new FieldDefinition('asset', new Domain(ValueType::Text, values: ['CHIP']), default: 'CHIP');
        }
        if ($id === 'holdem') {
            $fields[] = new FieldDefinition('stackPolicy', new Domain(ValueType::Text,
                values: ['fixed_stack', 'individual_buy_in']), default: 'fixed_stack');
        }

        return new ProfileDefinition($id, ...$fields);
    }
}
