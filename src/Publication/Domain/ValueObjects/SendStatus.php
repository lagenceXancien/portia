<?php

declare(strict_types=1);

namespace Publication\Domain\ValueObjects;

enum SendStatus: string
{
    case QUEUED = 'queued';
    case SENDING = 'sending';
    case COMPLETED = 'completed';
    case PARTIAL = 'partial';
    case FAILED = 'failed';
}
