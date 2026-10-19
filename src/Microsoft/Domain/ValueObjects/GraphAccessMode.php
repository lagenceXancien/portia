<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum GraphAccessMode: string
{
    case DELEGATED = 'delegated';
    case SERVICE = 'service';
}
