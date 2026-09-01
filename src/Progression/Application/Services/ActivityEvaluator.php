<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Repositories\LearningActivityAttemptRepositoryInterface;
use Progression\Domain\ValueObjects\LearningActivityStatus;
use Progression\Domain\ValueObjects\LearningEvaluationVerdict;
use Psr\Log\LoggerInterface;

class ActivityEvaluator
{
    public function __construct(
        private ActivityEvaluationContractValidator $validator,
        private LearningActivityAttemptRepositoryInterface $attempts,
        private ?MasteryTracker $masteryTracker = null,
        private ?ActivityEvaluationContentGenerator $contentGenerator = null,
        private ?AdaptiveRemediationService $remediationService = null,
        private ?MemoryCardService $memoryCardService = null,
        private ?LoggerInterface $logger = null,
        private ?ActivityEvaluationQualityGate $qualityGate = null
    ) {
    }

    public function submit(
        LearningActivityEntity $activity,
        ?string $answerText = null,
        ?array $answerJson = null
    ): LearningActivityAttemptEntity {
        $attempt = new LearningActivityAttemptEntity($activity, $answerText, $answerJson);
        $evaluationSource = 'ai';
        $fallbackReason = null;

        // An audio-only attempt without transcript (or any attempt without
        // evaluable content) stays pending: a reliable correction is never
        // fabricated from nothing.
        if ($this->hasEvaluableContent($attempt)) {
            $evaluation = $this->contentGenerator?->generate($activity, $attempt);
        } else {
            $evaluation = null;
            $fallbackReason = 'awaiting_evaluable_content';
        }

        if ($evaluation !== null && !$this->isQualityAcceptable($evaluation, $attempt, $activity)) {
            $evaluation = null;
            $fallbackReason = 'quality_gate_rejected';
        }

        if ($evaluation === null) {
            $evaluationSource = 'fallback';
            $fallbackReason ??= $this->contentGenerator === null
                ? 'ai_evaluator_not_configured'
                : 'ai_unavailable_or_invalid';
            $this->logger?->warning('Activity evaluation fallback generated.', [
                'activity_id' => (string) $activity->getId(),
                'activity_type' => $activity->getType()->value,
                'goal_id' => (string) $activity->getGoal()->getId(),
            ]);
            $evaluation = [
                'schema_version' => ActivityEvaluationContractValidator::SCHEMA_VERSION,
                'attempt_id' => (string) $attempt->getId(),
                'evaluation_source' => $evaluationSource,
                'quality_status' => 'degraded_fallback',
                'fallback_reason' => $fallbackReason,
            ];
            $attempt->setEvaluation($evaluation, null, null);
            if ($activity->getStatus() !== LearningActivityStatus::COMPLETED) {
                $activity->setStatus(LearningActivityStatus::STARTED);
            }
            $this->attempts->add($attempt);
            $this->attempts->flush();

            return $attempt;
        }

        $evaluation += [
            'evaluation_source' => $evaluationSource,
            'quality_status' => $evaluationSource === 'ai' ? 'ai_validated' : 'degraded_fallback',
            'fallback_reason' => $fallbackReason,
        ];

        $attempt->setEvaluation(
            $evaluation,
            (int) $evaluation['score'],
            LearningEvaluationVerdict::tryFrom((string) $evaluation['verdict'])
                ?? LearningEvaluationVerdict::REMEDIATE
        );
        $activity->setStatus($evaluationSource === 'ai'
            ? LearningActivityStatus::COMPLETED
            : LearningActivityStatus::STARTED);

        $this->attempts->add($attempt);
        $this->attempts->flush();

        if ($evaluationSource === 'ai') {
            $this->masteryTracker?->recordAttempt($attempt);
            $this->remediationService?->createForAttempt($attempt);
            $this->memoryCardService?->createFromAttempt($attempt);
        }

        return $attempt;
    }

    private function hasEvaluableContent(LearningActivityAttemptEntity $attempt): bool
    {
        if (trim((string) $attempt->getAnswerText()) !== '') {
            return true;
        }

        $answerJson = $attempt->getAnswerJson();

        foreach (['text', 'transcript', 'explanation'] as $key) {
            if (is_string($answerJson[$key] ?? null) && trim((string) $answerJson[$key]) !== '') {
                return true;
            }
        }

        foreach (['selected_option_ids', 'ordered_item_ids', 'matches', 'matrix_scores', 'conversation_turns'] as $key) {
            if (is_array($answerJson[$key] ?? null) && $answerJson[$key] !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $evaluation
     */
    private function isQualityAcceptable(
        array $evaluation,
        LearningActivityAttemptEntity $attempt,
        LearningActivityEntity $activity
    ): bool {
        try {
            ($this->qualityGate ?? new ActivityEvaluationQualityGate())->assertAcceptable($evaluation, $attempt);
            return true;
        } catch (\Throwable $th) {
            $this->logger?->warning('Activity evaluation AI rejected by quality gate.', [
                'activity_id' => (string) $activity->getId(),
                'activity_type' => $activity->getType()->value,
                'goal_id' => (string) $activity->getGoal()->getId(),
                'reason' => $th->getMessage(),
            ]);

            return false;
        }
    }
}
