<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

enum WatchFeedbackType: string
{
    case USEFUL = 'useful';
    case NOT_RELEVANT = 'not_relevant';
    case FALSE_POSITIVE = 'false_positive';
}
