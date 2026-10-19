<?php

declare(strict_types=1);

namespace Rag\Domain\ValueObjects;

enum RagOperationStatus: string
{
    case PENDING = 'pending';
    case PROCESSING = 'processing';
    case RETRY_WAIT = 'retry_wait';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case UNKNOWN_OUTCOME = 'unknown_outcome';
    case CANCELLED = 'cancelled';
}
