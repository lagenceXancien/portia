<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum CoachingFrequency: string
{
    case MANUAL = 'manual';
    case DAILY = 'daily';
    case SELECTED_DAYS = 'selected_days';
    case WEEKLY = 'weekly';
}
