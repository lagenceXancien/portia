<?php

declare(strict_types=1);

namespace Microsoft\Application\Graph;

enum GraphCapability: string
{
    case BROWSE = 'browse';
    case IMPORT = 'import';
    case WRITE = 'write';
    case HEALTH = 'health';
    /** Read-only: a member's groups and whether their account still exists (trou n°4). */
    case DIRECTORY = 'directory';
}
