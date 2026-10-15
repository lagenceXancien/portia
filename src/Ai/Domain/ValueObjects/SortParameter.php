<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

enum SortParameter: string
{
    case ID = 'id';
    case CREATED_AT = 'created_at';
    case UPDATED_AT = 'updated_at';
    case TITLE = 'title';

    /** When the item was published to the community feed. */
    case COMMUNITY_SHARED_AT = 'community_shared_at';
}
