<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum LearningEvaluationVerdict: string
{
    case PASS = 'pass';
    case RETRY = 'retry';
    case REMEDIATE = 'remediate';
    case FAIL = 'fail';

    /**
     * @return array<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn(self $verdict): string => $verdict->value,
            self::cases()
        );
    }
}
