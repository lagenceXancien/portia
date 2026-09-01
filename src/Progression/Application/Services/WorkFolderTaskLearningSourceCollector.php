<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use DateTimeInterface;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;

class WorkFolderTaskLearningSourceCollector
{
    public function __construct(
        private WorkFolderTaskRepositoryInterface $tasks
    ) {
    }

    /**
     * @return array<ActivityLearningSourceEntity>
     */
    public function collect(
        LearningGoalEntity $goal,
        ?DateTimeInterface $start = null,
        ?DateTimeInterface $end = null,
        int $limit = 20
    ): array {
        if (!$goal->allowsSourceType(ActivityLearningSourceType::TASK)) {
            return [];
        }

        $excludedProjectIds = array_map('strval', $goal->getExcludedProjectIds());
        $sources = [];
        $tasks = $this->tasks
            ->filterByWorkspace($goal->getWorkspace())
            ->createdBetween($start, $end)
            ->sortByCreated(SortDirection::DESC)
            ->setMaxResults(new MaxResults(max(1, $limit)));

        foreach ($tasks as $task) {
            $taskUser = $task->getUser();
            if ($taskUser === null || !$taskUser->getId()->equals($goal->getUser()->getId())) {
                continue;
            }

            $folder = $task->getFolder();
            $folderId = (string) $folder->getId();

            if (in_array($folderId, $excludedProjectIds, true)) {
                continue;
            }

            $text = trim($task->getTitle() . "\n" . (string) $task->getDescription());

            if ($text === '') {
                continue;
            }

            $source = new ActivityLearningSourceEntity(
                $goal->getWorkspace(),
                $goal->getUser(),
                ActivityLearningSourceType::TASK,
                $text,
                (string) $task->getId()
            );
            $source
                ->setSourceTitle($task->getTitle())
                ->setMetadata([
                    'project_id' => $folderId,
                    'project_name' => $folder->getName(),
                    'task_status' => $task->getStatus()->value,
                    'task_priority' => $task->getPriority()->value,
                ]);

            $sources[] = $source;
        }

        return $sources;
    }
}
