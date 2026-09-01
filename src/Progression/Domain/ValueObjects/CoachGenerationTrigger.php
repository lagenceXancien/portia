<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum CoachGenerationTrigger: string
{
    case ONBOARDING = 'onboarding';
    case MANUAL = 'manual';
    case SCHEDULED = 'scheduled';
}
