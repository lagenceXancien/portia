<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

enum WatchSourceAuthority: string
{
    case STANDARD = 'standard';
    case PRIMARY = 'primary';
}
