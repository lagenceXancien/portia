<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

enum WatchStatus: string
{
    case ACTIVE = 'active';
    case PAUSED = 'paused';
    case ARCHIVED = 'archived';
}
