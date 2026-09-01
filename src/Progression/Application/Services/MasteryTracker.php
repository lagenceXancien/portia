<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\LearningActivityAttemptEntity;
use Progression\Domain\Entities\LearningMasterySnapshotEntity;
use Progression\Domain\Repositories\LearningMasterySnapshotRepositoryInterface;

class MasteryTracker
{
    public function __construct(
        private LearningMasterySnapshotRepositoryInterface $snapshots
    ) {
    }

    public function recordAttempt(LearningActivityAttemptEntity $attempt): LearningMasterySnapshotEntity
    {
        $evaluation = $attempt->getEvaluationJson();
        $delta = is_array($evaluation['mastery_delta'] ?? null) ? $evaluation['mastery_delta'] : [];
        $targetKey = trim((string) ($delta['target_id'] ?? $attempt->getActivity()->getType()->value));
        $change = (float) ($delta['change'] ?? 0);
        $existing = $this->findExisting($attempt, $targetKey);
        $previousScore = $existing?->getMasteryScore() ?? 50;
        $nextScore = max(0, min(100, (int) round($previousScore + ($change * 100))));
        $evidence = [
            'attempt_id' => (string) $attempt->getId(),
            'activity_id' => (string) $attempt->getActivity()->getId(),
            'session_id' => (string) $attempt->getSession()->getId(),
            'score' => $attempt->getScore(),
            'verdict' => $attempt->getVerdict()?->value,
            'change' => $change,
        ];

        if ($existing instanceof LearningMasterySnapshotEntity) {
            $snapshot = $existing->update($nextScore, $evidence);
        } else {
            $snapshot = new LearningMasterySnapshotEntity(
                $attempt->getGoal(),
                $targetKey,
                $this->targetLabel($targetKey),
                $nextScore,
                $evidence
            );
            $this->snapshots->add($snapshot);
        }

        $this->snapshots->flush();

        return $snapshot;
    }

    private function findExisting(
        LearningActivityAttemptEntity $attempt,
        string $targetKey
    ): ?LearningMasterySnapshotEntity {
        foreach ($this->snapshots->filterByGoal($attempt->getGoal())->filterByTargetKey($targetKey) as $snapshot) {
            if ($snapshot instanceof LearningMasterySnapshotEntity) {
                return $snapshot;
            }
        }

        return null;
    }

    private function targetLabel(string $targetKey): string
    {
        return ucfirst(str_replace('_', ' ', $targetKey));
    }
}
