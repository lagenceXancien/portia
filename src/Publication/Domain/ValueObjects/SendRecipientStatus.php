<?php

declare(strict_types=1);

namespace Publication\Domain\ValueObjects;

enum SendRecipientStatus: string
{
    case QUEUED = 'queued';
    case SENT = 'sent';
    case FAILED = 'failed';
}
