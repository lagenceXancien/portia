<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

enum WatchDeliveryStatus: string
{
    case PENDING = 'pending';
    case DELIVERING = 'delivering';
    case DELIVERED = 'delivered';
    case ACKNOWLEDGED = 'acknowledged';
    case FAILED = 'failed';
}
