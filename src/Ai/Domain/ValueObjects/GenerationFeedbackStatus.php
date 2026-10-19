<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

enum GenerationFeedbackStatus: string
{
    case NEW = 'new';
    case IN_REVIEW = 'in_review';
    case RESOLVED = 'resolved';
    case DISMISSED = 'dismissed';
}
