<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

enum WatchMode: string
{
    case URL = 'url';
    case TOPIC = 'topic';
    case HYBRID = 'hybrid';
}
