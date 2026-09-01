<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum GoalStatus: string
{
    case ACTIVE = 'active';
    case PAUSED = 'paused';
    case ARCHIVED = 'archived';
}
