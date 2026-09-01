<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningActivityEntity;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\ValueObjects\LearningActivityType;
use Progression\Domain\ValueObjects\LearningCoachType;
use Progression\Domain\ValueObjects\LearningEvaluationVerdict;

class AdaptiveRemediationService
{
    public function __construct(
        private LearningActivityRepositoryInterface $activities,
        private ?AdaptiveRemediationContentGenerator $contentGenerator = null
    ) {
    }

    public function createForAttempt(LearningActivityAttemptEntity $attempt): ?LearningActivityEntity
    {
        $verdict = $attempt->getVerdict();

        if ($verdict === LearningEvaluationVerdict::PASS || $verdict === null) {
            return null;
        }

        if ($verdict === LearningEvaluationVerdict::RETRY) {
            $retry = $this->makeAiActivityFromAttempt(
                $attempt,
                'retry',
                ['retry_from_attempt_id' => (string) $attempt->getId()]
            );

            if ($retry === null) {
                return null;
            }

            $this->activities->add($retry);
            $this->activities->flush();

            return $retry;
        }

        $remediation = $this->makeAiActivityFromAttempt(
            $attempt,
            'remediate',
            ['source_attempt_id' => (string) $attempt->getId()]
        );

        if ($remediation === null) {
            return null;
        }

        $this->activities->add($remediation);
        $this->activities->flush();

        return $remediation;
    }

    public function createRetry(LearningActivityEntity $activity, ?string $reason = null): ?LearningActivityEntity
    {
        $remediation = $this->makeAiActivityFromRetryRequest(
            $activity,
            $reason,
            ['retry_requested_from_activity_id' => (string) $activity->getId()]
        );

        if ($remediation === null) {
            return null;
        }

        $this->activities->add($remediation);
        $this->activities->flush();

        return $remediation;
    }

    /**
     * @param array<string,mixed> $rubricMetadata
     */
    private function makeAiActivityFromAttempt(
        LearningActivityAttemptEntity $attempt,
        string $mode,
        array $rubricMetadata
    ): ?LearningActivityEntity {
        if (!$this->contentGenerator instanceof AdaptiveRemediationContentGenerator) {
            return null;
        }

        $contract = $this->contentGenerator->generateForAttempt($attempt, $mode);

        return $this->activityFromContract($attempt->getActivity(), $contract, $rubricMetadata);
    }

    /**
     * @param array<string,mixed> $rubricMetadata
     */
    private function makeAiActivityFromRetryRequest(
        LearningActivityEntity $activity,
        ?string $reason,
        array $rubricMetadata
    ): ?LearningActivityEntity {
        if (!$this->contentGenerator instanceof AdaptiveRemediationContentGenerator) {
            return null;
        }

        $contract = $this->contentGenerator->generateForRetryRequest($activity, $reason);

        return $this->activityFromContract($activity, $contract, $rubricMetadata);
    }

    /**
     * @param null|array<string,mixed> $contract
     * @param array<string,mixed> $rubricMetadata
     */
    private function activityFromContract(
        LearningActivityEntity $sourceActivity,
        ?array $contract,
        array $rubricMetadata
    ): ?LearningActivityEntity {
        if ($contract === null) {
            return null;
        }

        $payload = $contract['payload'] ?? null;
        $rubric = $contract['hidden_rubric'] ?? null;

        if (!is_array($payload) || !is_array($rubric)) {
            return null;
        }

        try {
            $type = LearningActivityType::from((string) ($contract['type'] ?? ''));
            $coachType = LearningCoachType::fromDomainCoachType($sourceActivity->getGoal()->getCoachType());

            if (!$type->isAllowedForCoach($coachType)) {
                return null;
            }

            return new LearningActivityEntity(
                $sourceActivity->getSession(),
                $type,
                (string) ($contract['title'] ?? ''),
                (string) ($contract['instruction'] ?? ''),
                (string) ($contract['interaction_mode'] ?? ''),
                $payload,
                array_merge(
                    $rubric,
                    ['remediation_content_source' => 'ai'],
                    $rubricMetadata,
                    $this->aiCostMetadata($contract)
                ),
                $this->nextPosition($sourceActivity)
            );
        } catch (\ValueError) {
            return null;
        }
    }

    /**
     * @param array<string,mixed> $contract
     * @return array<string,float>
     */
    private function aiCostMetadata(array $contract): array
    {
        return is_numeric($contract['ai_cost'] ?? null)
            ? ['remediation_ai_cost' => (float) $contract['ai_cost']]
            : [];
    }

    private function nextPosition(LearningActivityEntity $activity): int
    {
        $position = $activity->getPosition();

        foreach ($this->activities->filterBySession($activity->getSession()) as $sessionActivity) {
            $position = max($position, $sessionActivity->getPosition());
        }

        return $position + 1;
    }
}
