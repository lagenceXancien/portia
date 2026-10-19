<?php

declare(strict_types=1);

namespace Rag\Domain\ValueObjects;

enum RagDocumentStatus: string
{
    case PENDING = 'pending';
    case INDEXING = 'indexing';
    case READY = 'ready';
    case STALE = 'stale';
    case DELETING = 'deleting';
    case DELETED = 'deleted';
    case FAILED = 'failed';
    case UNKNOWN_OUTCOME = 'unknown_outcome';
}
