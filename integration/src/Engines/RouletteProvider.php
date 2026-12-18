<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Engines;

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

final class RouletteProvider extends DemoEngineProvider
{
    public function describe(): EngineDescriptor
    {
        return new EngineDescriptor('roulette', 'Test roulette', new EngineCapabilities(false, false, true), new ProfileDefinition('european',
            new FieldDefinition('baseBetChips', new Domain(ValueType::Integer, Unit::WholeChips, 1, 500), FieldShape::Interval,
                default: ['min' => 1, 'max' => 50]), new FieldDefinition('pockets', new Domain(ValueType::Integer, values: [37, 38]), default: 37),
            new FieldDefinition('asset', new Domain(ValueType::Text, values: ['CHIP']), required: false)));
    }

    public function restore(InstanceId $id): EngineInstance
    {
        $this->requireInstance($id);
        return new RouletteInstance($this->store, $id);
    }
}
