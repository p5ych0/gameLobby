<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests\Support;

use DomainException;
use P5ych0\GameLobby\Engine\EngineInstance;
use P5ych0\GameLobby\Engine\EngineProvider;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Engine\ValidatedSpec;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Policy\RuleRegistry;
use P5ych0\GameLobby\Policy\SpecValidator;
use P5ych0\GameLobby\Storage\Transaction;

abstract class FixtureProvider implements EngineProvider
{
    public bool $failCreate = false;

    public function __construct(protected readonly EngineRecords $store, protected readonly RuleRegistry $rules)
    {
    }

    public function transaction(): Transaction
    {
        return $this->store->unit;
    }

    public function validate(ItemSpec $spec, RoomPolicy $room): ValidatedSpec
    {
        return (new SpecValidator($this->rules))->validate($this->describe(), $spec, $room);
    }

    public function create(ValidatedSpec $spec, InstanceId $id): EngineInstance
    {
        $this->store->create($id->value, ['spec' => $spec->toArray(), 'revision' => 0, 'busy' => false,
            'closed' => false, 'members' => [], 'rounds' => 0, 'consentInvalidations' => 0]);
        if ($this->failCreate) {
            throw new DomainException('Injected failure after engine creation.');
        }

        return $this->restore($id);
    }
}
