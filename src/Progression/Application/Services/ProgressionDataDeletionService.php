<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Repositories\ActivityLearningSourceRepositoryInterface;
use Progression\Domain\Repositories\CoachSessionFeedbackRepositoryInterface;
use Progression\Domain\Repositories\CoachSessionRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityAttemptRepositoryInterface;
use Progression\Domain\Repositories\LearningActivityRepositoryInterface;
use Progression\Domain\Repositories\LearningGoalRepositoryInterface;
use Progression\Domain\Repositories\LearningMasterySnapshotRepositoryInterface;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ProgressionDataDeletionService
{
    public function __construct(
        private LearningGoalRepositoryInterface $goals,
        private ActivityLearningSourceRepositoryInterface $sources,
        private CoachSessionRepositoryInterface $sessions,
        private CoachSessionFeedbackRepositoryInterface $feedback,
        private LearningActivityRepositoryInterface $activities,
        private LearningActivityAttemptRepositoryInterface $attempts,
        private LearningMemoryCardRepositoryInterface $memoryCards,
        private LearningMasterySnapshotRepositoryInterface $snapshots
    ) {
    }

    /**
     * @return array<string,int>
     */
    public function deleteGoal(LearningGoalEntity $goal, bool $flush = true): array
    {
        $counts = $this->emptyCounts();
        $counts['attempts'] += $this->removeAll($this->attempts->filterByGoal($goal), fn($attempt): mixed => $this->attempts->remove($attempt));
        $counts['memory_cards'] += $this->removeAll($this->memoryCards->filterByGoal($goal), fn($card): mixed => $this->memoryCards->remove($card));
        $counts['mastery_snapshots'] += $this->removeAll($this->snapshots->filterByGoal($goal), fn($snapshot): mixed => $this->snapshots->remove($snapshot));
        $counts['feedback'] += $this->removeAll($this->feedback->filterByGoal($goal), fn($feedback): mixed => $this->feedback->remove($feedback));
        $counts['activities'] += $this->removeAll($this->activities->filterByGoal($goal), fn($activity): mixed => $this->activities->remove($activity));
        $counts['sessions'] += $this->removeAll($this->sessions->filterByGoal($goal), fn($session): mixed => $this->sessions->remove($session));

        $this->goals->remove($goal);
        $counts['goals']++;

        if ($flush) {
            $this->flushAll();
        }

        return $counts;
    }

    /**
     * @return array<string,int>
     */
    public function deleteWorkspaceUserData(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $counts = $this->emptyCounts();

        foreach (iterator_to_array($this->goals->filterByWorkspace($workspace)->filterByUser($user)) as $goal) {
            $counts = $this->mergeCounts($counts, $this->deleteGoal($goal, false));
        }

        $counts['sources'] += $this->removeAll(
            $this->sources->filterByWorkspace($workspace)->filterByUser($user),
            fn($source): mixed => $this->sources->remove($source)
        );

        $this->flushAll();

        return $counts;
    }

    /**
     * @return array<string,int>
     */
    private function emptyCounts(): array
    {
        return [
            'goals' => 0,
            'sources' => 0,
            'sessions' => 0,
            'feedback' => 0,
            'activities' => 0,
            'attempts' => 0,
            'memory_cards' => 0,
            'mastery_snapshots' => 0,
        ];
    }

    /**
     * @param iterable<mixed> $items
     */
    private function removeAll(iterable $items, callable $remove): int
    {
        $count = 0;

        foreach (iterator_to_array($items) as $item) {
            $remove($item);
            $count++;
        }

        return $count;
    }

    /**
     * @param array<string,int> $base
     * @param array<string,int> $extra
     * @return array<string,int>
     */
    private function mergeCounts(array $base, array $extra): array
    {
        foreach ($extra as $key => $count) {
            $base[$key] = ($base[$key] ?? 0) + $count;
        }

        return $base;
    }

    private function flushAll(): void
    {
        $this->attempts->flush();
        $this->memoryCards->flush();
        $this->snapshots->flush();
        $this->feedback->flush();
        $this->activities->flush();
        $this->sessions->flush();
        $this->sources->flush();
        $this->goals->flush();
    }
}
