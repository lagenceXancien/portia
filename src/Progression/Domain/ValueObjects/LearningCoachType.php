<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum LearningCoachType: string
{
    case PROFESSIONAL_ENGLISH = 'professional_english';
    case SKILL = 'skill_coach';
    case COMMUNICATION = 'communication_coach';
    case PROJECT = 'project_coach';
    case PRODUCTIVITY = 'productivity_coach';
    case LEADERSHIP = 'leadership_coach';
    case SALES = 'sales_coach';
    case CUSTOMER_SUCCESS = 'customer_success_coach';
    case STRATEGY = 'strategy_coach';

    public static function fromDomainCoachType(CoachType $coachType): self
    {
        return match ($coachType) {
            CoachType::ENGLISH => self::PROFESSIONAL_ENGLISH,
            CoachType::SKILL => self::SKILL,
            CoachType::COMMUNICATION => self::COMMUNICATION,
            CoachType::PROJECT => self::PROJECT,
            CoachType::PRODUCTIVITY => self::PRODUCTIVITY,
            CoachType::LEADERSHIP => self::LEADERSHIP,
            CoachType::SALES => self::SALES,
            CoachType::CUSTOMER_SUCCESS => self::CUSTOMER_SUCCESS,
            CoachType::STRATEGY => self::STRATEGY,
        };
    }

    public static function fromGoalTypeCode(LearningGoalTypeCode $goalType): self
    {
        return match ($goalType) {
            LearningGoalTypeCode::PROFESSIONAL_ENGLISH => self::PROFESSIONAL_ENGLISH,
            LearningGoalTypeCode::JOB_SKILL => self::SKILL,
            LearningGoalTypeCode::COMMUNICATION => self::COMMUNICATION,
            LearningGoalTypeCode::PROJECT_MANAGEMENT => self::PROJECT,
            LearningGoalTypeCode::PRODUCTIVITY => self::PRODUCTIVITY,
            LearningGoalTypeCode::LEADERSHIP => self::LEADERSHIP,
            LearningGoalTypeCode::SALES => self::SALES,
            LearningGoalTypeCode::CUSTOMER_SUCCESS => self::CUSTOMER_SUCCESS,
            LearningGoalTypeCode::STRATEGY => self::STRATEGY,
        };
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
