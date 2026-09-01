<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum CoachingIntensity: string
{
    case LIGHT = 'light';
    case STANDARD = 'standard';
    case DEEP = 'deep';
}
