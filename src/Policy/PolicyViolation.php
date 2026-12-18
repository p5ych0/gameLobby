<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Policy;

use DomainException;

final class PolicyViolation extends DomainException
{
    public function __construct(public readonly string $reason, public readonly string $path)
    {
        parent::__construct($reason.' at '.$path);
    }
}
