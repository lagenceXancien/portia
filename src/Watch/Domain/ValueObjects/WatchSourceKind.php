<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

enum WatchSourceKind: string
{
    case URL = 'url';
    case DOMAIN = 'domain';
    case QUERY = 'query';
}
