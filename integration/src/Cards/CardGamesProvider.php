<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use InvalidArgumentException;
use DomainException;
use P5ych0\GameIntegration\Command\ResponseAuthorizer;
use P5ych0\GameIntegration\Command\StartAuthorizer;
use P5ych0\GameLobby\Catalog\Room;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GameLobby\Engine\EngineDescriptor;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GameLobby\Engine\EngineInstance;
use P5ych0\GameLobby\Engine\EngineProvider;
use P5ych0\GameLobby\Engine\ItemSpec;
use P5ych0\GameLobby\Engine\ValidatedSpec;
use P5ych0\GameLobby\Identity\InstanceId;
use P5ych0\GameLobby\Policy\PolicyViolation;
use P5ych0\GameLobby\Policy\RoomPolicy;
use P5ych0\GameLobby\Policy\RuleRegistry;
use P5ych0\GameLobby\Policy\SpecValidator;

final readonly class CardGamesProvider implements EngineProvider, ResponseAuthorizer, StartAuthorizer
{
    public function __construct(private CardRuntime $runtime, private CardSchema $schema, private RuleRegistry $rules)
    {
    }

    public function transaction(): PgUnit
    {
        return $this->runtime->unit;
    }

    public function describe(): EngineDescriptor
    {
        return $this->schema->describe();
    }

    public function validate(ItemSpec $spec, RoomPolicy $room): ValidatedSpec
    {
        $terms = (new SpecValidator($this->rules))->validate($this->describe(), $spec, $room);
        try {
            $config = $this->runtime->configuration->table($terms);
            if ($config->allowedPlayers !== $terms->spec->fields['players']) {
                throw new PolicyViolation('unsupported_roster', 'fields.players');
            }
        } catch (InvalidArgumentException) {
            throw new PolicyViolation('invalid_game_options', 'fields');
        }

        return $terms;
    }

    public function create(ValidatedSpec $spec, InstanceId $id): EngineInstance
    {
        $actor = $this->runtime->actors->owner($spec->ownerId ?? throw new PolicyViolation('missing_owner', 'owner'));
        $this->runtime->tables->create($actor, $this->runtime->configuration->table($spec), $id->value);
        $this->runtime->unit->faults->hit('after-engine');

        return $this->restore($id);
    }

    public function restore(InstanceId $id): EngineInstance
    {
        $this->runtime->store->find($id->value);

        return new CardInstance($this->runtime, $id);
    }

    public function authorizeStart(InstanceId $id, Room $room): void
    {
        $this->runtime->rosterAccess->require($id, $room);
    }

    public function authorizeResponse(InstanceId $id, AccessContext $actor, ?string $action, bool $replay): void
    {
        if ($action === 'reconnect' && !$replay) {
            if ($this->runtime->store->find($id->value)->seat($actor->requirePlayer()) === null) {
                throw new DomainException('Only the authenticated seat owner can reconnect.');
            }

            return;
        }
        $this->runtime->tables->view($id->value, $this->runtime->actors->from($actor));
    }
}
