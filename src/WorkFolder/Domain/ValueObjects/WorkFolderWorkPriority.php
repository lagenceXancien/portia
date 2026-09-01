<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

enum WorkFolderWorkPriority: string
{
    case LOW = 'low';
    case NORMAL = 'normal';
    case HIGH = 'high';
    case URGENT = 'urgent';
}
