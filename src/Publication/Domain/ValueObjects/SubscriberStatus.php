<?php

declare(strict_types=1);

namespace Publication\Domain\ValueObjects;

enum SubscriberStatus: string
{
    case PENDING = 'pending';
    case ACTIVE = 'active';
    case UNSUBSCRIBED = 'unsubscribed';
    case BOUNCED = 'bounced';
    case SUPPRESSED = 'suppressed';
}
