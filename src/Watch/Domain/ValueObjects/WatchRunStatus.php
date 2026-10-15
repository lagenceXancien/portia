<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

enum WatchRunStatus: string
{
    case PENDING = 'pending';
    case LAUNCHING = 'launching';
    case RUNNING = 'running';
    case PARTIAL = 'partial';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';
}
