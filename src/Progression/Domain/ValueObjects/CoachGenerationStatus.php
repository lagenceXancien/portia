<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum CoachGenerationStatus: string
{
    case RUNNING = 'running';
    case PUBLISHED = 'published';
    case QUARANTINED = 'quarantined';
    case FAILED = 'failed';
}
