<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum SharePointWriteState: string
{
    case PENDING = 'pending';
    case AUTHORIZED = 'authorized';
    case RUNNING = 'running';
    case SUCCEEDED = 'succeeded';
    case CONFLICT = 'conflict';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';
    case UNKNOWN_OUTCOME = 'unknown_outcome';
}
