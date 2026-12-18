<?php

declare(strict_types=1);

namespace P5ych0\GameIntegration\Player;

enum ProviderMode: string
{
    case Success = 'success';
    case Refused = 'refused';
    case Pending = 'pending';
    case Unavailable = 'unavailable';
    case TimeoutAfterSuccess = 'timeout_after_success';
}
