<?php

declare(strict_types=1);

namespace Access\Domain\ValueObjects;

enum LinkShareMode: string
{
    case LOCKED = 'locked';
    case VIEWER = 'viewer';
    case FOLDER_ROLE = 'folder_role';
}
