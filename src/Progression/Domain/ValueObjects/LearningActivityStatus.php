<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum LearningActivityStatus: string
{
    case READY = 'ready';
    case STARTED = 'started';
    case COMPLETED = 'completed';
    case NEEDS_REVIEW = 'needs_review';
    case IGNORED = 'ignored';
    case ARCHIVED = 'archived';
}
