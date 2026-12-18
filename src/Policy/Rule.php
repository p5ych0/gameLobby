<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

interface Rule
{
    public function key(): string;

    public function scope(): RuleScope;

    public function validate(mixed $required, string $path): void;

    public function check(mixed $required, RuleContext $context): void;
}
