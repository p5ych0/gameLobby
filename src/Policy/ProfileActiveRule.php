<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

final readonly class ProfileActiveRule implements Rule
{
    public function key(): string
    {
        return 'profileActive';
    }

    public function scope(): RuleScope
    {
        return RuleScope::Player;
    }

    public function validate(mixed $required, string $path): void
    {
        if (!is_bool($required)) {
            throw new PolicyViolation('invalid_requirement', $path);
        }
    }

    public function check(mixed $required, RuleContext $context): void
    {
        if ($required && !$context->actor->profileActive && $context->stage !== RuleStage::Exit) {
            throw new PolicyViolation('inactive_profile', 'actor.profileActive');
        }
    }
}
