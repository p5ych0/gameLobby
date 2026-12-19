<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Cards;

use P5ych0\CardGames\Table\TableActor;
use P5ych0\GameLobby\Access\AccessContext;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\ProfileRepository;
use P5ych0\GamePlayer\Profile\ProfileStatus;

final readonly class CardActor
{
    public function __construct(private ProfileRepository $profiles)
    {
    }

    public function from(AccessContext $context): TableActor
    {
        if ($context->playerId === null) {
            return TableActor::system();
        }
        $profile = $this->profiles->get(new PlayerId($context->playerId));

        return TableActor::authenticated($context->playerId, $context->controllerId, $profile->displayName);
    }

    public function owner(string $owner, string $controller = 'catalogue-system'): TableActor
    {
        return $this->from(AccessContext::verified($owner, $controller, true));
    }

    public function active(string $player): bool
    {
        return $this->profiles->get(new PlayerId($player))->status === ProfileStatus::Active;
    }
}
