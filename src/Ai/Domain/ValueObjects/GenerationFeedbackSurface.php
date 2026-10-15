<?php

declare(strict_types=1);

namespace Ai\Domain\ValueObjects;

enum GenerationFeedbackSurface: string
{
    case IMAGINE = 'imagine';
    case VIDEO = 'video';
    case VISUAL_STUDIO = 'visual_studio';
}
