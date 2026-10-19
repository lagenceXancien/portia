<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum SelectedGrantState: string
{
    case PENDING = 'pending';
    case VERIFIED = 'verified';
    case REVOKED = 'revoked';
}
