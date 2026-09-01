<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum LearningGoalTypeCode: string
{
    case PROFESSIONAL_ENGLISH = 'professional_english';
    case JOB_SKILL = 'job_skill';
    case COMMUNICATION = 'communication';
    case PROJECT_MANAGEMENT = 'project_management';
    case PRODUCTIVITY = 'productivity';
    case LEADERSHIP = 'leadership';
    case SALES = 'sales';
    case CUSTOMER_SUCCESS = 'customer_success';
    case STRATEGY = 'strategy';

    public static function fromDomainGoalType(GoalType $goalType): self
    {
        return match ($goalType) {
            GoalType::PROFESSIONAL_ENGLISH => self::PROFESSIONAL_ENGLISH,
            GoalType::JOB_SKILLS => self::JOB_SKILL,
            GoalType::COMMUNICATION => self::COMMUNICATION,
            GoalType::PROJECT_MANAGEMENT => self::PROJECT_MANAGEMENT,
            GoalType::PRODUCTIVITY => self::PRODUCTIVITY,
            GoalType::LEADERSHIP => self::LEADERSHIP,
            GoalType::SALES => self::SALES,
            GoalType::CUSTOMER_SUCCESS => self::CUSTOMER_SUCCESS,
            GoalType::STRATEGY => self::STRATEGY,
        };
    }

    public static function tryFromCode(string $code): ?self
    {
        if ($code === 'job_skills') {
            return self::JOB_SKILL;
        }

        return self::tryFrom($code);
    }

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
