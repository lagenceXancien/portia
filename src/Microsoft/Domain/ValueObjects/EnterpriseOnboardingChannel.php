<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum EnterpriseOnboardingChannel: string
{
    case ASSISTED = 'assisted';
    case SELF_SERVICE = 'self_service';
}
