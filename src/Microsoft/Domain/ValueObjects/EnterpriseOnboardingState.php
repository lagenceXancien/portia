<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum EnterpriseOnboardingState: string
{
    case DRAFT = 'draft';
    case INVITED = 'invited';
    case CONSENTED = 'consented';
    case VERIFIED = 'verified';
    case ACTIVE = 'active';
    case EXPIRED = 'expired';
    case CANCELLED = 'cancelled';
}
