<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Command;

use P5ych0\GameIntegration\Player\HostAccess;
use P5ych0\GameIntegration\Storage\PgUnit;
use P5ych0\GamePlayer\Profile\PlayerContext;

final readonly class CommandGateway
{
    public function __construct(private PgUnit $unit, private HostAccess $identities, private CommandAccess $access,
        private Receipts $receipts, private CommandDispatcher $commands)
    {
    }

    public function execute(PlayerContext $verified, CommandEnvelope $command): array
    {
        (new CommandInput())->validate($command);
        $response = $this->unit->run(function () use ($verified, $command): array {
            $actor = $this->identities->current($verified);
            $this->access->require($command, $actor);
            $actor = $this->identities->current($verified);
            $saved = $this->receipts->find($command, $actor);
            if ($saved !== null) {
                $this->access->require($command, $actor, true);

                $this->identities->requireCurrent($actor);

                return $saved;
            }
            $this->access->requireExecution($command);
            $actor = $this->identities->current($verified);
            $response = $this->commands->execute($command, $actor);
            $this->identities->requireCurrent($actor);
            $this->receipts->save($command, $actor, $response);

            return $response;
        });
        $this->unit->faults->hit('after-commit');

        return $response;
    }
}
