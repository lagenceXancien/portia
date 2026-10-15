<?php

declare(strict_types=1);

namespace Rag\Domain\ValueObjects;

enum SharePointAccessDecision: string
{
    case ALLOW = 'allow';
    case DENY = 'deny';
    case UNKNOWN = 'unknown';
}
