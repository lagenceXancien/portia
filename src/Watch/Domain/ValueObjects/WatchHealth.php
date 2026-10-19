<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

enum WatchHealth: string
{
    case HEALTHY = 'healthy';
    case DEGRADED = 'degraded';
    case ERROR = 'error';
}
