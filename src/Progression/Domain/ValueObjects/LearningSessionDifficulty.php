<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum LearningSessionDifficulty: string
{
    case BEGINNER = 'beginner';
    case INTERMEDIATE = 'intermediate';
    case ADVANCED = 'advanced';

    /**
     * @return array<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn(self $difficulty): string => $difficulty->value,
            self::cases()
        );
    }
}
