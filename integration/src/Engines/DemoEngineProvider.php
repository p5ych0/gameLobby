<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Engines;

use DomainException;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameLobby\Engine\EngineInstance;
use P5ych0\GameLobby\Engine\EngineProvider;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Engine\PublicListings;
use P5ych0\GameLobby\Engine\ValidatedSpec;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Policy\RuleRegistry;
use P5ych0\GameLobby\Policy\SpecValidator;

/** Extension contract demonstrations, without real-money wagering or payout mathematics. */
abstract class DemoEngineProvider implements EngineProvider, PublicListings
{
    public function __construct(protected readonly DemoEngineStore $store, protected readonly RuleRegistry $rules)
    {
    }

    public function transaction(): PgUnit
    {
        return $this->store->unit;
    }

    public function validate(ItemSpec $spec, RoomPolicy $room): ValidatedSpec
    {
        return (new SpecValidator($this->rules))->validate($this->describe(), $spec, $room);
    }

    public function create(ValidatedSpec $spec, InstanceId $id): EngineInstance
    {
        if ($spec->spec->engineId !== $this->describe()->id) {
            throw new DomainException('Cannot create an instance for a different provider.');
        }
        $this->store->create($id->value, ['spec' => $spec->toArray(), 'revision' => 0, 'busy' => false,
            'closed' => false, 'members' => [], 'rounds' => 0, 'consentInvalidations' => 0]);
        $this->store->unit->faults->hit('after-engine');

        return $this->restore($id);
    }

    public function listings(array $ids): array
    {
        return $this->store->listings($this->describe()->id, $ids);
    }
}
