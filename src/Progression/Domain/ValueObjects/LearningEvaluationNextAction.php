<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum LearningEvaluationNextAction: string
{
    case CONTINUE = 'continue';
    case RETRY = 'retry';
    case REMEDIATE = 'remediate';
    case INCREASE_DIFFICULTY = 'increase_difficulty';
    case CREATE_MEMORY_CARD = 'create_memory_card';

    /**
     * @return array<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn(self $action): string => $action->value,
            self::cases()
        );
    }
}
