<?php

declare(strict_types=1);

namespace Rag\Domain\ValueObjects;

enum RagUsageKind: string
{
    case INGESTION = 'ingestion';
    case CONTEXT = 'context';
    case STORAGE = 'storage';
}
