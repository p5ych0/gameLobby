<?php

declare(strict_types=1);

namespace P5ych0\GameLobby\Storage;

use Closure;

interface Transaction
{
    /** Nested calls join their caller; external I/O is forbidden while active. */
    public function run(Closure $operation): mixed;

    public function active(): bool;
}
