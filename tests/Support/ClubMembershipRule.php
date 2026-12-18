<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Tests\Support;

use P5ych0\GameLobby\Policy\PolicyViolation;
use P5ych0\GameLobby\Policy\Rule;
use P5ych0\GameLobby\Policy\RuleContext;
use P5ych0\GameLobby\Policy\RuleScope;
use P5ych0\GameLobby\Policy\RuleStage;

final readonly class ClubMembershipRule implements Rule
{
    public function key(): string
    {
        return 'club';
    }

    public function scope(): RuleScope
    {
        return RuleScope::Player;
    }

    public function validate(mixed $required, string $path): void
    {
        if (!is_string($required) || $required === '') {
            throw new PolicyViolation('invalid_club', $path);
        }
    }

    public function check(mixed $required, RuleContext $context): void
    {
        if ($context->stage !== RuleStage::Exit && !in_array($required, $context->actor->claims['clubs'] ?? [], true)) {
            throw new PolicyViolation('club_membership_required', 'actor.clubs');
        }
    }
}
