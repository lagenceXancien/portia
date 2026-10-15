<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum MicrosoftConnectionState: string
{
    case PENDING = 'pending';
    case ACTIVE = 'active';
    case SUSPENDED = 'suspended';
    case REVOKED = 'revoked';
}
