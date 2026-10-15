<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

enum WatchSignalDisposition: string
{
    case REVIEW = 'review';
    case DIGEST = 'digest';
    case IMMEDIATE = 'immediate';
    case DISMISSED = 'dismissed';
}
