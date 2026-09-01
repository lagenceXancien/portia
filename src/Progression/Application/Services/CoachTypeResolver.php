<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;

class CoachTypeResolver
{
    public function resolve(GoalType $goalType): CoachType
    {
        return match ($goalType) {
            GoalType::PROFESSIONAL_ENGLISH => CoachType::ENGLISH,
            GoalType::JOB_SKILLS => CoachType::SKILL,
            GoalType::COMMUNICATION => CoachType::COMMUNICATION,
            GoalType::PROJECT_MANAGEMENT => CoachType::PROJECT,
            GoalType::PRODUCTIVITY => CoachType::PRODUCTIVITY,
            GoalType::LEADERSHIP => CoachType::LEADERSHIP,
            GoalType::SALES => CoachType::SALES,
            GoalType::CUSTOMER_SUCCESS => CoachType::CUSTOMER_SUCCESS,
            GoalType::STRATEGY => CoachType::STRATEGY,
        };
    }
}
