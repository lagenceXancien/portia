<?php

declare(strict_types=1);

namespace Rag\Domain\ValueObjects;

enum RagClassification: string
{
    case PUBLIC = 'public';
    case INTERNAL = 'internal';
    case CONFIDENTIAL = 'confidential';
    case CRITICAL = 'critical';
}
