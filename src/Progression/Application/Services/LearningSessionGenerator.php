<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use DateTimeInterface;
use InvalidArgumentException;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\CoachSessionEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Entities\LearningMemoryCardEntity;
use Progression\Domain\Exceptions\CoachSessionGenerationFailedException;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Progression\Domain\ValueObjects\CoachGenerationReason;
use Progression\Domain\ValueObjects\GoalStatus;
use Progression\Domain\ValueObjects\LearningActivityType;
use Progression\Domain\ValueObjects\SensitivityLevel;
use Psr\Log\LoggerInterface;

class LearningSessionGenerator
{
    public function __construct(
        private ActivityLearningSourceService $sourceService,
        private PedagogicalPlanner $planner,
        private LearningSessionContractValidator $validator,
        private CoachSessionRepositoryInterface $sessions,
        private LearningActivityRepositoryInterface $activities,
        private LearningMemoryCardRepositoryInterface $memoryCards,
        private ?LearningSessionContentGenerator $contentGenerator = null,
        private ?CoachFeedbackContextBuilder $feedbackContextBuilder = null,
        private ?LearningSessionQualityGate $qualityGate = null,
        private ?LoggerInterface $logger = null,
        private ?CoachEvidencePackBuilder $evidencePackBuilder = null,
        private ?LearningSessionContractRepairer $contractRepairer = null,
        private ?CoachGenerationFailureClassifier $failureClassifier = null
    ) {
    }

    private int $lastSessionRetryCount = 0;

    private int $lastSessionRepairCount = 0;

    public function lastSessionRetryCount(): int
    {
        return $this->lastSessionRetryCount;
    }

    public function lastSessionRepairCount(): int
    {
        return $this->lastSessionRepairCount;
    }

    /**
     * @param array<ActivityLearningSourceEntity> $runtimeSources
     */
    public function generate(
        LearningGoalEntity $goal,
        ?DateTimeInterface $periodStart = null,
        ?DateTimeInterface $periodEnd = null,
        array $runtimeSources = [],
        ?CoachEvidencePack $evidencePack = null
    ): CoachSessionEntity {
        $this->lastSessionRetryCount = 0;
        $this->lastSessionRepairCount = 0;

        if ($goal->getStatus() !== GoalStatus::ACTIVE) {
            throw new InvalidArgumentException('Only active learning goals can generate learning sessions.');
        }

        $sources = $evidencePack instanceof CoachEvidencePack
            ? array_values(array_filter(
                $runtimeSources,
                fn(mixed $source): bool => $source instanceof ActivityLearningSourceEntity
                    && $this->sourceAllowedForGoal($source, $goal)
            ))
            : $this->mergeSources(
                $runtimeSources,
                $this->sourceService->forGoal($goal, $periodStart, $periodEnd),
                $goal
            );
        $evidencePack ??= $this->buildEvidencePack($sources, $goal);
        $feedbackContext = $this->feedbackContextBuilder?->build($goal) ?? [];
        $plan = $this->planner->plan($goal, $sources, $feedbackContext, $evidencePack);
        if (
            ($plan['plan_quality_status'] ?? null) === 'degraded_fallback'
            && ($plan['plan_fallback_reason'] ?? null) !== 'ai_planner_not_configured'
        ) {
            $reason = CoachGenerationReason::tryFrom((string) ($plan['plan_fallback_reason'] ?? ''))
                ?? CoachGenerationReason::QUALITY_REJECTED;

            throw new CoachSessionGenerationFailedException(
                $reason,
                (string) ($plan['plan_fallback_message'] ?? 'Pedagogical plan was not reliable enough to prepare a coach session.'),
                [
                    'stage' => 'planner',
                    'failure_code' => $this->failureCode((string) ($plan['plan_fallback_message'] ?? ''), $reason),
                    'planner_retry_count' => (int) ($plan['planner_retry_count'] ?? 0),
                ]
            );
        }

        if ($this->contentGenerator === null) {
            throw new CoachSessionGenerationFailedException(
                CoachGenerationReason::PROVIDER_UNAVAILABLE,
                'Learning session AI generator is not configured.',
                [
                    'stage' => 'session',
                    'failure_code' => 'provider_unavailable',
                ]
            );
        }

        $contract = $this->prepareContract($this->contentGenerator->generate($plan, $goal), $plan);

        if ($contract === null) {
            $this->lastSessionRetryCount = 1;
            $contract = $this->prepareContract(
                $this->contentGenerator->generate($plan + [
                    'retry_attempt' => 1,
                    'previous_failure_reason' => $this->contentGenerator->lastFailureReason()?->value ?? CoachGenerationReason::PROVIDER_UNAVAILABLE->value,
                    'quality_feedback' => $this->contentGenerator->lastFailureMessage() ?? 'Learning session generator returned invalid JSON or no contract.',
                ], $goal),
                $plan
            );
        } elseif (!$this->isQualityAcceptable($contract, $plan)) {
            $repaired = $this->prepareContract($contract, $plan, $this->lastQualityRejection);

            if ($repaired !== $contract && $this->isQualityAcceptable($repaired, $plan)) {
                $contract = $repaired;
            } else {
                $this->lastSessionRetryCount = 1;
                $contract = $this->prepareContract(
                    $this->contentGenerator->generate($plan + [
                        'retry_attempt' => 1,
                        'previous_failure_reason' => CoachGenerationReason::QUALITY_REJECTED->value,
                        'quality_feedback' => $this->lastQualityRejection,
                    ], $goal),
                    $plan,
                    $this->lastQualityRejection
                );
            }
        }

        if ($contract !== null && !$this->isQualityAcceptable($contract, $plan)) {
            $failureMessage = $this->lastQualityRejection ?? 'Learning session quality gate rejected the AI output.';
            $this->logger?->warning('Learning session AI generation rejected by quality gate.', [
                'goal_id' => (string) $goal->getId(),
                'coach_type' => $goal->getCoachType()->value,
                'reason' => $failureMessage,
            ]);
            throw new CoachSessionGenerationFailedException(
                CoachGenerationReason::QUALITY_REJECTED,
                $failureMessage,
                [
                    'stage' => 'session',
                    'failure_code' => $this->failureCode($failureMessage, CoachGenerationReason::QUALITY_REJECTED),
                    'planner_retry_count' => (int) ($plan['planner_retry_count'] ?? 0),
                    'session_retry_count' => $this->lastSessionRetryCount,
                    'session_repair_count' => $this->lastSessionRepairCount,
                ]
            );
        }

        if ($contract === null) {
            $reason = $this->contentGenerator->lastFailureReason() ?? CoachGenerationReason::PROVIDER_UNAVAILABLE;
            throw new CoachSessionGenerationFailedException(
                $reason,
                $this->contentGenerator->lastFailureMessage() ?? 'Learning session AI generator did not return a valid contract.',
                [
                    'stage' => 'session',
                    'failure_code' => $this->failureCode($this->contentGenerator->lastFailureMessage(), $reason),
                    'planner_retry_count' => (int) ($plan['planner_retry_count'] ?? 0),
                    'session_retry_count' => $this->lastSessionRetryCount,
                    'session_repair_count' => $this->lastSessionRepairCount,
                ]
            );
        }

        ($this->qualityGate ?? new LearningSessionQualityGate())->assertAcceptable(
            $this->qualityContract($contract, $plan)
        );

        $aiCost = is_numeric($contract['ai_cost'] ?? null) ? (float) $contract['ai_cost'] : null;
        $plannerAiCost = is_numeric($plan['plan_ai_cost'] ?? null) ? (float) $plan['plan_ai_cost'] : null;
        $totalAiCost = $this->totalAiCost($plannerAiCost, $aiCost);

        $session = new CoachSessionEntity(
            $goal,
            (string) $contract['title'],
            LearningSessionContractValidator::SCHEMA_VERSION,
            $contract + [
                'prompt_payload' => $plan,
                'evidence_ids' => $evidencePack->ids(),
                'evidence' => $evidencePack->evidence(),
                'content_source' => 'ai',
                'quality_status' => 'ai_validated',
                'quality_metrics' => [
                    'source_count' => count($sources),
                    'evidence_count' => $evidencePack->count(),
                    'evidence_type_counts' => $evidencePack->typeCounts(),
                    'activity_count' => count($contract['activities']),
                    'memory_seed_count' => count($contract['memory_seed']),
                    'planner_source' => (string) ($plan['plan_source'] ?? 'unknown'),
                    'planner_quality_status' => (string) ($plan['plan_quality_status'] ?? 'unknown'),
                    'planner_fallback_reason' => $plan['plan_fallback_reason'] ?? null,
                    'planner_retry_count' => (int) ($plan['planner_retry_count'] ?? 0),
                    'planner_repair_count' => (int) ($plan['planner_repair_count'] ?? 0),
                    'session_retry_count' => $this->lastSessionRetryCount,
                    'session_repair_count' => $this->lastSessionRepairCount,
                    'fallback_reason' => null,
                    'planner_ai_cost' => $plannerAiCost,
                    'ai_cost' => $aiCost,
                    'total_ai_cost' => $totalAiCost,
                ],
            ]
        );
        $session->setSourcePeriod($periodStart, $periodEnd);
        $session->setRelevanceScore($sources === [] ? 45 : 85);

        $this->sessions->add($session);

        foreach ($contract['activities'] as $activity) {
            $interactionType = trim((string) ($activity['interaction_type'] ?? ''));
            $payload = is_array($activity['payload'] ?? null) ? $activity['payload'] : [];

            if (is_array($activity['interaction_payload'] ?? null) && $activity['interaction_payload'] !== []) {
                $payload['interaction_payload'] = $activity['interaction_payload'];
            }

            $this->activities->add(new LearningActivityEntity(
                $session,
                LearningActivityType::from((string) $activity['type']),
                (string) $activity['title'],
                (string) $activity['instruction'],
                $interactionType !== '' ? $interactionType : (string) $activity['interaction_mode'],
                $payload,
                is_array($activity['hidden_rubric'] ?? null) ? $activity['hidden_rubric'] : [],
                (int) $activity['position']
            ));
        }

        foreach ($contract['memory_seed'] as $card) {
            $this->memoryCards->add(new LearningMemoryCardEntity(
                $goal,
                (string) $card['front'],
                (string) $card['back'],
                (string) ($card['context'] ?? ''),
                $session
            ));
        }

        $this->sessions->flush();

        return $session;
    }

    private function totalAiCost(?float $plannerAiCost, ?float $sessionAiCost): ?float
    {
        if ($plannerAiCost === null && $sessionAiCost === null) {
            return null;
        }

        return (float) ($plannerAiCost ?? 0.0) + (float) ($sessionAiCost ?? 0.0);
    }

    /**
     * @param array<string,mixed> $contract
     * @param array<string,mixed> $plan
     */
    private ?string $lastQualityRejection = null;

    private function isQualityAcceptable(array $contract, array $plan): bool
    {
        try {
            ($this->qualityGate ?? new LearningSessionQualityGate())->assertAcceptable(
                $this->qualityContract($contract, $plan)
            );
            $this->lastQualityRejection = null;
            return true;
        } catch (InvalidArgumentException $th) {
            $this->lastQualityRejection = $th->getMessage();
            return false;
        }
    }

    /**
     * @param array<string,mixed> $contract
     * @param array<string,mixed> $plan
     * @return array<string,mixed>
     */
    private function qualityContract(array $contract, array $plan): array
    {
        $snippets = is_array($plan['source_snippets'] ?? null) ? $plan['source_snippets'] : [];
        $evidenceIds = is_array($plan['evidence_ids'] ?? null) ? $plan['evidence_ids'] : [];

        return $contract + [
            'source_snippets' => array_values(array_filter(
                $snippets,
                static fn(mixed $snippet): bool => is_string($snippet) && trim($snippet) !== ''
            )),
            'evidence_ids' => array_values(array_filter(
                $evidenceIds,
                static fn(mixed $id): bool => is_string($id) && trim($id) !== ''
            )),
        ];
    }

    /**
     * @param array<string,mixed>|null $contract
     * @param array<string,mixed> $plan
     * @return array<string,mixed>|null
     */
    private function prepareContract(?array $contract, array $plan, ?string $failureMessage = null): ?array
    {
        if ($contract === null) {
            return null;
        }

        $repaired = ($this->contractRepairer ?? new LearningSessionContractRepairer())->repair(
            $contract,
            $plan,
            $failureMessage
        );

        if ($repaired !== $contract) {
            $this->lastSessionRepairCount++;
        }

        return $repaired;
    }

    private function failureCode(?string $message, ?CoachGenerationReason $reason = null): string
    {
        return ($this->failureClassifier ?? new CoachGenerationFailureClassifier())->code($message, $reason);
    }

    /**
     * @param list<ActivityLearningSourceEntity> $sources
     */
    private function buildEvidencePack(array $sources, LearningGoalEntity $goal): CoachEvidencePack
    {
        $counts = [];
        foreach ($sources as $source) {
            $type = $source->getSourceType()->value;
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }

        $context = new CoachContext(
            $sources,
            $goal->getAllowedSourceTypes(),
            $counts
        );

        return ($this->evidencePackBuilder ?? new CoachEvidencePackBuilder())->build($context, $goal);
    }

    /**
     * @param array<ActivityLearningSourceEntity> $first
     * @param array<ActivityLearningSourceEntity> $second
     * @return array<ActivityLearningSourceEntity>
     */
    private function mergeSources(array $first, array $second, LearningGoalEntity $goal): array
    {
        $seen = [];
        $merged = [];

        foreach (array_merge($first, $second) as $source) {
            if (!$source instanceof ActivityLearningSourceEntity || !$this->sourceAllowedForGoal($source, $goal)) {
                continue;
            }

            $key = $source->getSourceType()->value . ':' . (string) $source->getSourceId() . ':' . $source->getSourceText();

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $merged[] = $source;
        }

        return $merged;
    }

    private function sourceAllowedForGoal(ActivityLearningSourceEntity $source, LearningGoalEntity $goal): bool
    {
        if (!$source->getWorkspace()->getId()->equals($goal->getWorkspace()->getId())
            || !$source->getUser()->getId()->equals($goal->getUser()->getId())
        ) {
            return false;
        }

        if (!$goal->allowsSourceType($source->getSourceType())) {
            return false;
        }

        if (in_array($source->getSensitivityLevel(), [SensitivityLevel::PRIVATE, SensitivityLevel::SENSITIVE], true)) {
            return false;
        }

        $excludedProjectIds = array_map('strval', $goal->getExcludedProjectIds());
        $metadata = $source->getMetadata();
        $projectId = isset($metadata['project_id']) ? (string) $metadata['project_id'] : null;

        if ($projectId !== null && in_array($projectId, $excludedProjectIds, true)) {
            return false;
        }

        return $source->getSourceType()->value !== 'project'
            || $source->getSourceId() === null
            || !in_array($source->getSourceId(), $excludedProjectIds, true);
    }
}
