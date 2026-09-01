<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\LearningActivityType;
use Progression\Domain\ValueObjects\LearningCoachType;
use Progression\Domain\ValueObjects\LearningGoalTypeCode;
use Progression\Domain\ValueObjects\LearningSessionDifficulty;

class PedagogicalPlanner
{
    public function __construct(
        private ?PedagogicalPlanContentGenerator $contentGenerator = null
    ) {
    }

    /**
     * @param array<ActivityLearningSourceEntity> $sources
     * @param array<string,mixed> $feedbackContext
     * @return array<string,mixed>
     */
    public function plan(
        LearningGoalEntity $goal,
        array $sources,
        array $feedbackContext = [],
        ?CoachEvidencePack $evidencePack = null
    ): array
    {
        $fallbackPlan = $this->fallbackPlan($goal, $sources, $feedbackContext, $evidencePack);
        $aiPlan = null;
        $retryCount = 0;

        if ($this->contentGenerator !== null) {
            $aiPlan = $this->contentGenerator->generate($fallbackPlan, $goal);

            if ($aiPlan === null) {
                $retryCount = 1;
                $aiPlan = $this->contentGenerator->generate($fallbackPlan + [
                    'retry_attempt' => 1,
                    'previous_failure_reason' => $this->contentGenerator->lastFailureReason()?->value,
                    'quality_feedback' => $this->contentGenerator->lastFailureMessage(),
                ], $goal);
            }
        }

        if ($aiPlan !== null) {
            return $aiPlan + ['planner_retry_count' => $retryCount];
        }

        return $fallbackPlan + [
            'plan_source' => 'fallback',
            'plan_quality_status' => 'degraded_fallback',
            'planner_retry_count' => $retryCount,
            'plan_fallback_reason' => $this->contentGenerator === null
                ? 'ai_planner_not_configured'
                : ($this->contentGenerator->lastFailureReason()?->value ?? 'ai_unavailable_or_invalid'),
            'plan_fallback_message' => $this->contentGenerator?->lastFailureMessage(),
        ];
    }

    /**
     * @param array<ActivityLearningSourceEntity> $sources
     * @param array<string,mixed> $feedbackContext
     * @return array<string,mixed>
     */
    private function fallbackPlan(
        LearningGoalEntity $goal,
        array $sources,
        array $feedbackContext = [],
        ?CoachEvidencePack $evidencePack = null
    ): array
    {
        $goalType = LearningGoalTypeCode::fromDomainGoalType($goal->getGoalType());
        $coachType = LearningCoachType::fromDomainCoachType($goal->getCoachType());
        $difficulty = $this->difficulty($goal);
        $activityTypes = $this->activityTypes($coachType);
        $adaptation = $this->feedbackAdaptation($feedbackContext, $difficulty, $activityTypes);
        $duration = $goal->getIntensity()->value === 'deep' ? 14 : 8;

        return [
            'schema_version' => LearningSessionContractValidator::SCHEMA_VERSION,
            'goal_id' => (string) $goal->getId(),
            'goal_title' => $goal->getTitle(),
            'goal_type' => $goalType->value,
            'coach_type' => $coachType->value,
            'difficulty' => $adaptation['difficulty']->value,
            'estimated_duration_minutes' => max(6, min(24, $duration + $adaptation['duration_delta'])),
            'pedagogical_goal' => $this->pedagogicalGoal($goal, $coachType),
            'domain_context' => $this->domainContext($coachType),
            'business_context' => $this->businessContext($goal, $sources, $evidencePack),
            'mastery_targets' => $this->masteryTargets($coachType),
            'allowed_activity_types' => array_map(
                static fn(LearningActivityType $type): string => $type->value,
                LearningActivityType::forCoach($coachType)
            ),
            'activity_types' => array_map(
                static fn(LearningActivityType $type): string => $type->value,
                $adaptation['activity_types']
            ),
            'source_snippets' => $evidencePack?->snippets() ?? $this->sourceSnippets($sources),
            'evidence' => $evidencePack?->evidence() ?? [],
            'evidence_ids' => $evidencePack?->ids() ?? [],
            'feedback_context' => $feedbackContext,
            'rules' => [...$this->rules($coachType), ...$adaptation['rules']],
        ];
    }

    private function difficulty(LearningGoalEntity $goal): LearningSessionDifficulty
    {
        $text = strtolower(trim((string) $goal->getCurrentLevel() . ' ' . (string) $goal->getDesiredOutcome()));

        if (str_contains($text, 'avance') || str_contains($text, 'expert') || str_contains($text, 'senior')) {
            return LearningSessionDifficulty::ADVANCED;
        }

        if (str_contains($text, 'debut') || str_contains($text, 'basic') || str_contains($text, 'passable')) {
            return LearningSessionDifficulty::BEGINNER;
        }

        return LearningSessionDifficulty::INTERMEDIATE;
    }

    /**
     * @return array<LearningActivityType>
     */
    private function activityTypes(LearningCoachType $coachType): array
    {
        return match ($coachType) {
            LearningCoachType::PROFESSIONAL_ENGLISH => [
                LearningActivityType::DIAGNOSTIC_PROBE,
                LearningActivityType::MICRO_LESSON,
                LearningActivityType::TRANSLATION_DRILL,
                LearningActivityType::ROLEPLAY_SIMULATION,
                LearningActivityType::FINAL_ASSESSMENT,
            ],
            LearningCoachType::PROJECT => [
                LearningActivityType::DIAGNOSTIC_PROBE,
                LearningActivityType::PROJECT_TRIAGE,
                LearningActivityType::DECISION_AUDIT,
                LearningActivityType::ACTION_PLAN_CHALLENGE,
                LearningActivityType::FINAL_ASSESSMENT,
            ],
            LearningCoachType::SALES => [
                LearningActivityType::DIAGNOSTIC_PROBE,
                LearningActivityType::CASE_STUDY,
                LearningActivityType::OBJECTION_HANDLING,
                LearningActivityType::ROLEPLAY_SIMULATION,
                LearningActivityType::FINAL_ASSESSMENT,
            ],
            LearningCoachType::LEADERSHIP => [
                LearningActivityType::DIAGNOSTIC_PROBE,
                LearningActivityType::MANAGEMENT_FEEDBACK,
                LearningActivityType::DECISION_AUDIT,
                LearningActivityType::ROLEPLAY_SIMULATION,
                LearningActivityType::FINAL_ASSESSMENT,
            ],
            LearningCoachType::PRODUCTIVITY => [
                LearningActivityType::DIAGNOSTIC_PROBE,
                LearningActivityType::PRIORITIZATION_DRILL,
                LearningActivityType::PROCESS_BUILDER,
                LearningActivityType::ACTION_PLAN_CHALLENGE,
                LearningActivityType::FINAL_ASSESSMENT,
            ],
            LearningCoachType::COMMUNICATION => [
                LearningActivityType::DIAGNOSTIC_PROBE,
                LearningActivityType::CHOICE_CHALLENGE,
                LearningActivityType::REWRITE_TASK,
                LearningActivityType::ROLEPLAY_SIMULATION,
                LearningActivityType::FINAL_ASSESSMENT,
            ],
            LearningCoachType::CUSTOMER_SUCCESS => [
                LearningActivityType::DIAGNOSTIC_PROBE,
                LearningActivityType::CASE_STUDY,
                LearningActivityType::DECISION_AUDIT,
                LearningActivityType::ACTION_PLAN_CHALLENGE,
                LearningActivityType::FINAL_ASSESSMENT,
            ],
            LearningCoachType::STRATEGY => [
                LearningActivityType::DIAGNOSTIC_PROBE,
                LearningActivityType::CASE_STUDY,
                LearningActivityType::DECISION_AUDIT,
                LearningActivityType::PRIORITIZATION_DRILL,
                LearningActivityType::FINAL_ASSESSMENT,
            ],
            LearningCoachType::SKILL => [
                LearningActivityType::DIAGNOSTIC_PROBE,
                LearningActivityType::CASE_STUDY,
                LearningActivityType::PROCESS_BUILDER,
                LearningActivityType::ACTION_PLAN_CHALLENGE,
                LearningActivityType::FINAL_ASSESSMENT,
            ],
        };
    }

    /**
     * @param array<string,mixed> $feedbackContext
     * @param array<LearningActivityType> $activityTypes
     * @return array{
     *     difficulty: LearningSessionDifficulty,
     *     duration_delta: int,
     *     activity_types: array<LearningActivityType>,
     *     rules: array<int,string>
     * }
     */
    private function feedbackAdaptation(
        array $feedbackContext,
        LearningSessionDifficulty $difficulty,
        array $activityTypes
    ): array {
        $ratings = $this->stringIntMap($feedbackContext['recent_ratings'] ?? []);
        $recommendations = $this->stringList($feedbackContext['recommendations'] ?? []);
        $adjustments = $this->stringList($feedbackContext['adjustments'] ?? []);

        $signals = [
            ...array_keys(array_filter($ratings, static fn(int $count): bool => $count > 0)),
            ...$recommendations,
            ...$adjustments,
        ];
        $signalText = strtolower(implode(' ', $signals));

        $rules = [];
        $durationDelta = 0;
        $adaptedTypes = $activityTypes;

        if (str_contains($signalText, 'too_easy') || str_contains($signalText, 'increase_difficulty')) {
            $difficulty = $this->increaseDifficulty($difficulty);
            $durationDelta += 4;
            $adaptedTypes = $this->prioritizeChallengeActivities($adaptedTypes);
            $rules[] = 'Adaptation: user found the previous session too easy; raise difficulty, require applied reasoning, and avoid basic recall.';
        }

        if (str_contains($signalText, 'too_difficult') || str_contains($signalText, 'reduce difficulty')) {
            $difficulty = $this->decreaseDifficulty($difficulty);
            $durationDelta -= 2;
            $adaptedTypes = $this->prioritizeScaffoldActivities($adaptedTypes);
            $rules[] = 'Adaptation: user found the previous session too difficult; add scaffolding, examples, and one constrained practice step before assessment.';
        }

        if (
            str_contains($signalText, 'not_relevant')
            || str_contains($signalText, 'use_more_context')
            || str_contains($signalText, 'closer to the authorized work sources')
        ) {
            $rules[] = 'Adaptation: user questioned relevance; anchor every activity in a named authorized source snippet and reject generic examples.';
        }

        if ($rules === []) {
            return [
                'difficulty' => $difficulty,
                'duration_delta' => 0,
                'activity_types' => $activityTypes,
                'rules' => [],
            ];
        }

        return [
            'difficulty' => $difficulty,
            'duration_delta' => $durationDelta,
            'activity_types' => $adaptedTypes,
            'rules' => array_values(array_unique($rules)),
        ];
    }

    private function increaseDifficulty(LearningSessionDifficulty $difficulty): LearningSessionDifficulty
    {
        return match ($difficulty) {
            LearningSessionDifficulty::BEGINNER => LearningSessionDifficulty::INTERMEDIATE,
            LearningSessionDifficulty::INTERMEDIATE, LearningSessionDifficulty::ADVANCED => LearningSessionDifficulty::ADVANCED,
        };
    }

    private function decreaseDifficulty(LearningSessionDifficulty $difficulty): LearningSessionDifficulty
    {
        return match ($difficulty) {
            LearningSessionDifficulty::ADVANCED => LearningSessionDifficulty::INTERMEDIATE,
            LearningSessionDifficulty::INTERMEDIATE, LearningSessionDifficulty::BEGINNER => LearningSessionDifficulty::BEGINNER,
        };
    }

    /**
     * @param array<LearningActivityType> $activityTypes
     * @return array<LearningActivityType>
     */
    private function prioritizeChallengeActivities(array $activityTypes): array
    {
        return $this->moveActivityTypesBeforeFinalAssessment($activityTypes, [
            LearningActivityType::CASE_STUDY,
            LearningActivityType::DECISION_AUDIT,
            LearningActivityType::ROLEPLAY_SIMULATION,
            LearningActivityType::ACTION_PLAN_CHALLENGE,
            LearningActivityType::MANAGEMENT_FEEDBACK,
        ]);
    }

    /**
     * @param array<LearningActivityType> $activityTypes
     * @return array<LearningActivityType>
     */
    private function prioritizeScaffoldActivities(array $activityTypes): array
    {
        return $this->moveActivityTypesBeforeFinalAssessment($activityTypes, [
            LearningActivityType::MICRO_LESSON,
            LearningActivityType::CLOZE_EXERCISE,
            LearningActivityType::PHRASE_BUILDER,
            LearningActivityType::CHOICE_CHALLENGE,
            LearningActivityType::PROCESS_BUILDER,
        ]);
    }

    /**
     * @param array<LearningActivityType> $activityTypes
     * @param array<LearningActivityType> $priorities
     * @return array<LearningActivityType>
     */
    private function moveActivityTypesBeforeFinalAssessment(array $activityTypes, array $priorities): array
    {
        $diagnostic = [];
        $final = [];
        $prioritySet = [];
        $other = [];

        foreach ($activityTypes as $activityType) {
            if ($activityType === LearningActivityType::DIAGNOSTIC_PROBE) {
                $diagnostic[] = $activityType;
                continue;
            }

            if ($activityType === LearningActivityType::FINAL_ASSESSMENT) {
                $final[] = $activityType;
                continue;
            }

            if (in_array($activityType, $priorities, true)) {
                $prioritySet[] = $activityType;
                continue;
            }

            $other[] = $activityType;
        }

        return [...$diagnostic, ...$prioritySet, ...$other, ...$final];
    }

    /**
     * @return array<string,int>
     */
    private function stringIntMap(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $map = [];

        foreach ($value as $key => $count) {
            if (is_string($key) && is_int($count)) {
                $map[$key] = $count;
            }
        }

        return $map;
    }

    /**
     * @return array<int,string>
     */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn(mixed $item): bool => is_string($item) && trim($item) !== ''));
    }

    private function pedagogicalGoal(LearningGoalEntity $goal, LearningCoachType $coachType): string
    {
        $desired = trim((string) $goal->getDesiredOutcome());

        if ($desired !== '') {
            return $desired;
        }

        return match ($coachType) {
            LearningCoachType::PROFESSIONAL_ENGLISH => 'Transformer une situation de travail réelle en anglais professionnel utilisable.',
            LearningCoachType::PROJECT => 'Prioriser une situation projet et produire la prochaine action mesurable.',
            LearningCoachType::SALES => 'Transformer un contexte client en réponse commerciale utile.',
            LearningCoachType::LEADERSHIP => 'Formuler une décision ou un feedback managérial clair.',
            LearningCoachType::PRODUCTIVITY => "Transformer une charge de travail en système d'exécution priorisé.",
            LearningCoachType::COMMUNICATION => "Améliorer la clarté, le ton et l'impact d'un message professionnel.",
            LearningCoachType::CUSTOMER_SUCCESS => 'Diagnostiquer le risque client et choisir la prochaine action de valeur.',
            LearningCoachType::STRATEGY => 'Évaluer une décision selon impact, risque et cohérence business.',
            LearningCoachType::SKILL => 'Appliquer une compétence métier à une situation réelle.',
        };
    }

    private function domainContext(LearningCoachType $coachType): string
    {
        return match ($coachType) {
            LearningCoachType::PROFESSIONAL_ENGLISH => 'Langue professionnelle',
            LearningCoachType::PROJECT => 'Gestion de projet',
            LearningCoachType::SALES => 'Vente et relation client',
            LearningCoachType::LEADERSHIP => 'Leadership et management',
            LearningCoachType::PRODUCTIVITY => 'Productivité et organisation',
            LearningCoachType::COMMUNICATION => 'Communication professionnelle',
            LearningCoachType::CUSTOMER_SUCCESS => 'Customer success',
            LearningCoachType::STRATEGY => 'Stratégie et décision',
            LearningCoachType::SKILL => 'Compétence métier',
        };
    }

    /**
     * @param array<ActivityLearningSourceEntity> $sources
     */
    private function businessContext(LearningGoalEntity $goal, array $sources, ?CoachEvidencePack $evidencePack = null): string
    {
        $snippets = $evidencePack?->snippets() ?? $this->sourceSnippets($sources);
        $sourceEvidence = array_slice($snippets, 0, 2);

        $parts = array_filter([
            $goal->getJobTitle() ? 'Metier: ' . $goal->getJobTitle() : null,
            $goal->getResponsibilities() ? 'Responsabilites: ' . $goal->getResponsibilities() : null,
            $sourceEvidence !== [] ? 'Preuves autorisees: ' . implode(' | ', $sourceEvidence) : null,
        ]);

        return implode(' | ', $parts) ?: 'Aucun contexte source recent disponible.';
    }

    /**
     * @return array<int,array{id:string,label:string,success_criteria:array<int,string>}>
     */
    private function masteryTargets(LearningCoachType $coachType): array
    {
        return match ($coachType) {
            LearningCoachType::PROFESSIONAL_ENGLISH => [
                [
                    'id' => 'professional_expression',
                    'label' => 'Expression professionnelle',
                    'success_criteria' => ['Formulation claire.', 'Ton adapte.', 'Phrase reutilisable.'],
                ],
            ],
            LearningCoachType::PROJECT => [
                [
                    'id' => 'project_prioritization',
                    'label' => 'Priorisation projet',
                    'success_criteria' => ['Risque principal identifié.', 'Prochaine action mesurable.', 'Dépendance explicite.'],
                ],
            ],
            LearningCoachType::SALES => [
                [
                    'id' => 'commercial_response',
                    'label' => 'Réponse commerciale',
                    'success_criteria' => ['Objection reconnue.', 'Valeur reliée au besoin.', 'Prochaine étape proposée.'],
                ],
            ],
            LearningCoachType::LEADERSHIP => [
                [
                    'id' => 'management_decision',
                    'label' => 'Décision managériale',
                    'success_criteria' => ['Message clair.', 'Cadre ferme.', 'Suite actionnable.'],
                ],
            ],
            default => [
                [
                    'id' => 'applied_skill',
                    'label' => 'Application métier',
                    'success_criteria' => ['Analyse contextualisée.', 'Méthode explicite.', 'Action applicable.'],
                ],
            ],
        };
    }

    /**
     * @param array<ActivityLearningSourceEntity> $sources
     * @return array<int,string>
     */
    private function sourceSnippets(array $sources): array
    {
        $snippets = [];

        foreach ($sources as $source) {
            $text = preg_replace('/\s+/', ' ', trim($source->getSourceText())) ?: '';

            if ($text !== '') {
                $title = trim((string) ($source->getSourceTitle() ?? ''));
                $label = ucfirst(str_replace('_', ' ', $source->getSourceType()->value));
                $prefix = $title !== '' ? sprintf('[%s: %s] ', $label, $title) : sprintf('[%s] ', $label);
                $snippets[] = $prefix . mb_substr($text, 0, 320);
            }
        }

        return $snippets;
    }

    /**
     * @return array<int,string>
     */
    private function rules(LearningCoachType $coachType): array
    {
        $rules = [
            'Generate content for this single goal only.',
            'Use only authorized source snippets.',
            'Every activity must require a user action and include a hidden evaluation rubric.',
            'Do not generate static generic lessons or mere summaries.',
            'Feedback must be strict and professional.',
        ];

        if ($coachType !== LearningCoachType::PROFESSIONAL_ENGLISH) {
            $rules[] = 'Do not generate translation drills or language-only exercises unless the goal is explicitly multilingual.';
        }

        return $rules;
    }
}
