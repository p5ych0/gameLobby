<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Catalog;

use DomainException;
use P5ych0\GameLobby\Engine\EngineInstance;
use P5ych0\GameLobby\Engine\EngineProvider;
use P5ych0\GameLobby\Engine\EngineRegistry;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Engine\ValidatedSpec;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Policy\RuleRegistry;
use P5ych0\GameLobby\Policy\SpecValidator;
use P5ych0\GameLobby\Storage\Transaction;

final readonly class EngineAccess
{
    public function __construct(private EngineRegistry $engines, private Transaction $unit, private RuleRegistry $rules)
    {
    }

    public function provider(string $id): EngineProvider
    {
        $provider = $this->engines->get($id);
        if ($provider->transaction() !== $this->unit) {
            throw new DomainException('An engine and its catalogue must share the same transaction object.');
        }

        return $provider;
    }

    public function instance(RoomItem $item): EngineInstance
    {
        return $this->provider($item->terms->spec->engineId)->restore($item->instanceId);
    }

    public function validate(ItemSpec $spec, RoomPolicy $policy, string $owner): ValidatedSpec
    {
        $provider = $this->provider($spec->engineId);
        $validator = new SpecValidator($this->rules);
        $normalized = $validator->validate($provider->describe(), $spec, $policy);
        $providerTerms = $provider->validate($normalized->spec, $policy);
        $validated = $validator->validate($provider->describe(), $providerTerms->spec, $policy);

        return $validated->withOwner($owner);
    }
}
