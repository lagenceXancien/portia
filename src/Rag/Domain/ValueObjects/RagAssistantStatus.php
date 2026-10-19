<?php

declare(strict_types=1);

namespace Rag\Domain\ValueObjects;

enum RagAssistantStatus: string
{
    case INITIALIZING = 'initializing';
    case READY = 'ready';
    case DEGRADED = 'degraded';
    case DELETING = 'deleting';
    case DELETED = 'deleted';
}
