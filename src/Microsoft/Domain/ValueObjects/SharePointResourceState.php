<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum SharePointResourceState: string
{
    case PENDING = 'pending';
    case ACTIVE = 'active';
    case STALE = 'stale';
    case SUSPENDED = 'suspended';
    case REVOKED = 'revoked';
    case DELETED = 'deleted';
}
