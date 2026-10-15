<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum SharePointImportState: string
{
    case QUEUED = 'queued';
    case RETRY_WAIT = 'retry_wait';
    case DOWNLOADING = 'downloading';
    case SCANNING = 'scanning';
    case EXTRACTING = 'extracting';
    case INDEXING = 'indexing';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
    case CANCELLED = 'cancelled';
}
