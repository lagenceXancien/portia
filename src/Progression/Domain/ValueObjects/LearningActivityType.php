<?php

declare(strict_types=1);

namespace Progression\Domain\ValueObjects;

enum LearningActivityType: string
{
    case DIAGNOSTIC_PROBE = 'diagnostic_probe';
    case MICRO_LESSON = 'micro_lesson';
    case MEMORY_FLASHCARD = 'memory_flashcard';
    case CLOZE_EXERCISE = 'cloze_exercise';
    case PHRASE_BUILDER = 'phrase_builder';
    case TRANSLATION_DRILL = 'translation_drill';
    case CHOICE_CHALLENGE = 'choice_challenge';
    case ROLEPLAY_SIMULATION = 'roleplay_simulation';
    case REWRITE_TASK = 'rewrite_task';
    case CASE_STUDY = 'case_study';
    case DECISION_AUDIT = 'decision_audit';
    case PRIORITIZATION_DRILL = 'prioritization_drill';
    case PROCESS_BUILDER = 'process_builder';
    case OBJECTION_HANDLING = 'objection_handling';
    case MANAGEMENT_FEEDBACK = 'management_feedback';
    case PROJECT_TRIAGE = 'project_triage';
    case ACTION_PLAN_CHALLENGE = 'action_plan_challenge';
    case FINAL_ASSESSMENT = 'final_assessment';

    public function isAllowedForCoach(LearningCoachType $coachType): bool
    {
        return in_array($this, self::forCoach($coachType), true);
    }

    /**
     * @return array<self>
     */
    public static function forCoach(LearningCoachType $coachType): array
    {
        $shared = [
            self::DIAGNOSTIC_PROBE,
            self::MICRO_LESSON,
            self::MEMORY_FLASHCARD,
            self::ROLEPLAY_SIMULATION,
            self::FINAL_ASSESSMENT,
        ];

        return match ($coachType) {
            LearningCoachType::PROFESSIONAL_ENGLISH => [
                ...$shared,
                self::CLOZE_EXERCISE,
                self::PHRASE_BUILDER,
                self::TRANSLATION_DRILL,
                self::CHOICE_CHALLENGE,
                self::REWRITE_TASK,
            ],
            LearningCoachType::SKILL => [
                ...$shared,
                self::CASE_STUDY,
                self::PROCESS_BUILDER,
                self::ACTION_PLAN_CHALLENGE,
                self::DECISION_AUDIT,
            ],
            LearningCoachType::COMMUNICATION => [
                ...$shared,
                self::CHOICE_CHALLENGE,
                self::REWRITE_TASK,
                self::PHRASE_BUILDER,
                self::MANAGEMENT_FEEDBACK,
            ],
            LearningCoachType::PROJECT => [
                ...$shared,
                self::PROJECT_TRIAGE,
                self::PRIORITIZATION_DRILL,
                self::DECISION_AUDIT,
                self::PROCESS_BUILDER,
                self::ACTION_PLAN_CHALLENGE,
            ],
            LearningCoachType::PRODUCTIVITY => [
                ...$shared,
                self::PRIORITIZATION_DRILL,
                self::PROCESS_BUILDER,
                self::ACTION_PLAN_CHALLENGE,
                self::DECISION_AUDIT,
            ],
            LearningCoachType::LEADERSHIP => [
                ...$shared,
                self::MANAGEMENT_FEEDBACK,
                self::DECISION_AUDIT,
                self::CASE_STUDY,
                self::ACTION_PLAN_CHALLENGE,
            ],
            LearningCoachType::SALES => [
                ...$shared,
                self::OBJECTION_HANDLING,
                self::CHOICE_CHALLENGE,
                self::CASE_STUDY,
                self::ACTION_PLAN_CHALLENGE,
            ],
            LearningCoachType::CUSTOMER_SUCCESS => [
                ...$shared,
                self::CASE_STUDY,
                self::DECISION_AUDIT,
                self::OBJECTION_HANDLING,
                self::ACTION_PLAN_CHALLENGE,
            ],
            LearningCoachType::STRATEGY => [
                ...$shared,
                self::CASE_STUDY,
                self::DECISION_AUDIT,
                self::PRIORITIZATION_DRILL,
                self::ACTION_PLAN_CHALLENGE,
            ],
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
