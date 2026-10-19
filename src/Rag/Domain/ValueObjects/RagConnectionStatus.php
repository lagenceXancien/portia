<?php

declare(strict_types=1);

namespace Rag\Domain\ValueObjects;

enum RagConnectionStatus: string
{
    case DISABLED = 'disabled';
    case CONFIGURED = 'configured';
    case READY = 'ready';
    case DEGRADED = 'degraded';
    case REVOKED = 'revoked';
}
