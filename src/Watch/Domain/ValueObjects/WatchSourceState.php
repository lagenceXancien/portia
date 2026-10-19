<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

enum WatchSourceState: string
{
    case ACTIVE = 'active';
    case PAUSED = 'paused';
    case ERROR = 'error';
}
