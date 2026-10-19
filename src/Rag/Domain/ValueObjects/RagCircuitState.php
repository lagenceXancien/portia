<?php

declare(strict_types=1);

namespace Rag\Domain\ValueObjects;

enum RagCircuitState: string
{
    case CLOSED = 'closed';
    case OPEN = 'open';
    case HALF_OPEN = 'half_open';
}
