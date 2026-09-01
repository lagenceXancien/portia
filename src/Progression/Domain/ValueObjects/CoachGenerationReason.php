<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum CoachGenerationReason: string
{
    case QUALITY_REJECTED = 'quality_rejected';
    case PROVIDER_UNAVAILABLE = 'provider_unavailable';
    case BUDGET_REACHED = 'budget_reached';
    case COACH_DISABLED = 'coach_disabled';
    case UNEXPECTED_ERROR = 'unexpected_error';
    case INSUFFICIENT_SOURCES = 'insufficient_sources';
    case INVALID_CONTRACT = 'invalid_contract';
    case COACH_RUNTIME_MISSING = 'coach_runtime_missing';
    case COACH_RUNTIME_DISABLED = 'coach_runtime_disabled';
}
