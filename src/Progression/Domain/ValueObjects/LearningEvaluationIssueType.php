<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum LearningEvaluationIssueType: string
{
    case TONE = 'tone';
    case GRAMMAR = 'grammar';
    case CLARITY = 'clarity';
    case CONTEXT = 'context';
    case STRATEGY = 'strategy';
    case ACCURACY = 'accuracy';
    case METHOD = 'method';
    case JUDGMENT = 'judgment';
    case PRIORITIZATION = 'prioritization';
    case BUSINESS_RELEVANCE = 'business_relevance';
    case EXECUTION_QUALITY = 'execution_quality';

    /**
     * @return array<string>
     */
    public static function values(): array
    {
        return array_map(
            static fn(self $type): string => $type->value,
            self::cases()
        );
    }
}
