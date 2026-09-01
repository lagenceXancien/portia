<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum SensitivityLevel: string
{
    case NORMAL = 'normal';
    case PRIVATE = 'private';
    case SENSITIVE = 'sensitive';
}
