<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum DelegatedCredentialState: string
{
    case ACTIVE = 'active';
    case REAUTH_REQUIRED = 'reauth_required';
    case REVOKED = 'revoked';
}
