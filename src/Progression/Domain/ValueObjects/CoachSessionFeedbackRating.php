<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum CoachSessionFeedbackRating: string
{
    case USEFUL = 'useful';
    case TOO_EASY = 'too_easy';
    case TOO_DIFFICULT = 'too_difficult';
    case NOT_RELEVANT = 'not_relevant';
}
