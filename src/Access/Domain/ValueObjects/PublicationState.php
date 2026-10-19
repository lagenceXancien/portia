<?php

declare(strict_types=1);

namespace Access\Domain\ValueObjects;

enum PublicationState: string
{
    case UNPUBLISHED = 'unpublished';
    case PUBLIC = 'public';
    case PUBLIC_LINK = 'public_link';
    case SYSTEM = 'system';
}
