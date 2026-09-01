<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum CoachSessionStatus: string
{
    case READY = 'ready';
    case STARTED = 'started';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
}
