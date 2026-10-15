<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

enum WatchSignalSeverity: string
{
    case INFO = 'info';
    case LOW = 'low';
    case MEDIUM = 'medium';
    case HIGH = 'high';
    case CRITICAL = 'critical';
}
