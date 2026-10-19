<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

enum GenerationFeedbackCategory: string
{
    case RESULT_QUALITY = 'result_quality';
    case PROMPT_ADHERENCE = 'prompt_adherence';
    case VISUAL_ARTIFACT = 'visual_artifact';
    case AUDIO_QUALITY = 'audio_quality';
    case SAFETY = 'safety';
    case PERFORMANCE = 'performance';
    case OTHER = 'other';
}
