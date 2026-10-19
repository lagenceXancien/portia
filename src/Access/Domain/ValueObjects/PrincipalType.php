<?php

declare(strict_types=1);

namespace Access\Domain\ValueObjects;

enum PrincipalType: string
{
    case WORKSPACE = 'workspace';
    case USER = 'user';
}
