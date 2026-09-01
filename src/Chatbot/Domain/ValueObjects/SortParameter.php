<?php

declare(strict_types=1);

namespace Chatbot\Domain\ValueObjects;

enum SortParameter: string
{
    case ID = 'id';
    case CREATED_AT = 'created_at';
    case UPDATED_AT = 'updated_at';
    case LAST_SEEN_AT = 'last_seen_at';
    case NAME = 'name';
    case TITLE = 'title';
}
