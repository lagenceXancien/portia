<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum MicrosoftIdentityState: string
{
    case ACTIVE = 'active';
    case SUSPENDED = 'suspended';
    case REVOKED = 'revoked';
}
