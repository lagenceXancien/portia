<?php

declare(strict_types=1);

namespace WorkFolder\Domain\ValueObjects;

enum WorkFolderStatus: string
{
    case ACTIVE = 'active';
    case ARCHIVED = 'archived';
}
