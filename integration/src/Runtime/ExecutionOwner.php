<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Runtime;

use Fiber;
use Swoole\Coroutine;

final readonly class ExecutionOwner
{
    public function current(): string
    {
        $fiber = Fiber::getCurrent();
        $coroutine = class_exists(Coroutine::class) ? Coroutine::getCid() : -1;

        return getmypid().':'.$coroutine.':'.($fiber === null ? 0 : spl_object_id($fiber));
    }
}
