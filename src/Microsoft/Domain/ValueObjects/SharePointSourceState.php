<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum SharePointSourceState: string
{
    case PREPARING = 'preparing';
    case AVAILABLE = 'available';
    case ACTION_REQUIRED = 'action_required';
    case INTERRUPTED = 'interrupted';
    case SUSPENDED = 'suspended';
}
