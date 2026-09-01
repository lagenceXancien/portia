<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use DateTimeInterface;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

class WorkFolderProjectLearningSourceCollector
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders
    ) {
    }

    /**
     * @return array<ActivityLearningSourceEntity>
     */
    public function collect(
        LearningGoalEntity $goal,
        ?DateTimeInterface $start = null,
        ?DateTimeInterface $end = null,
        int $limit = 12
    ): array {
        if (!$goal->allowsSourceType(ActivityLearningSourceType::PROJECT)) {
            return [];
        }

        $excludedProjectIds = array_map('strval', $goal->getExcludedProjectIds());
        $sources = [];
        $folders = $this->folders
            ->filterByWorkspace($goal->getWorkspace())
            ->filterByType(WorkFolderType::PROJECT)
            ->filterByStatus(WorkFolderStatus::ACTIVE)
            ->createdBetween($start, $end)
            ->sortByCreated(SortDirection::DESC)
            ->setMaxResults(new MaxResults(max(1, $limit)));

        foreach ($folders as $folder) {
            $owner = $folder->getOwner();
            if ($owner === null || !$owner->getId()->equals($goal->getUser()->getId())) {
                continue;
            }

            $folderId = (string) $folder->getId();

            if (in_array($folderId, $excludedProjectIds, true)) {
                continue;
            }

            $text = trim($folder->getName() . "\n" . (string) $folder->getSummary());

            if ($text === '') {
                continue;
            }

            $source = new ActivityLearningSourceEntity(
                $goal->getWorkspace(),
                $goal->getUser(),
                ActivityLearningSourceType::PROJECT,
                $text,
                $folderId
            );
            $source
                ->setSourceTitle($folder->getName())
                ->setMetadata([
                    'project_id' => $folderId,
                    'project_name' => $folder->getName(),
                ]);

            $sources[] = $source;
        }

        return $sources;
    }
}
