<?php

declare(strict_types=1);

namespace Microsoft\Domain\ValueObjects;

enum SharePointProvenanceState: string
{
    case CURRENT = 'current';
    case SOURCE_CHANGED = 'source_changed';
    case SOURCE_MISSING = 'source_missing';
    case ACCESS_REVOKED = 'access_revoked';
    case DELETED_LOCAL = 'deleted_local';
}
