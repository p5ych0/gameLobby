<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Player;

use P5ych0\CardGames\Table\ParticipationPolicy;
use P5ych0\CardGames\Table\TableActor;
use P5ych0\CardGames\Table\TableConfig;
use P5ych0\GamePlayer\Identity\PlayerId;
use P5ych0\GamePlayer\Profile\ProfileRepository;
use P5ych0\GamePlayer\Profile\PlayerContext;
use P5ych0\GameLobby\Policy\RuleContext;
use P5ych0\GameLobby\Policy\RuleRegistry;
use P5ych0\GameLobby\Policy\RuleStage;

final readonly class ProfilePolicy implements ParticipationPolicy
{
    public function __construct(private ProfileRepository $profiles, private HostAccess $access, private RuleRegistry $rules)
    {
    }

    public function require(TableActor $actor, TableConfig $config, string $operation): void
    {
        if (!$actor->isSystem()) {
            $this->profiles->get(new PlayerId($actor->playerId))->requireActive();
            $current = $this->access->current(new PlayerContext(new PlayerId($actor->playerId), $actor->controllerId));
            $stage = match ($operation) {
                'start' => RuleStage::Start, 'join' => RuleStage::Enter, 'create' => RuleStage::Add,
                default => RuleStage::Action,
            };
            $this->rules->check($config->entryRequirements, new RuleContext($stage, $current));
        }
    }
}
