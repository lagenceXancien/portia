<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

enum GenerationFeedbackSentiment: string
{
    case USEFUL = 'useful';
    case PROBLEM = 'problem';
}
