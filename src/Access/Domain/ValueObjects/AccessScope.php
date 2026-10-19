<?php

declare(strict_types=1);

namespace Access\Domain\ValueObjects;

enum AccessScope: string
{
    case PRIVATE = 'private';
    case RESTRICTED = 'restricted';
    case WORKSPACE = 'workspace';
}
