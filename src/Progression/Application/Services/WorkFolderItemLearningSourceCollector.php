<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use DateTimeInterface;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderItemType;

class WorkFolderItemLearningSourceCollector
{
    public function __construct(
        private WorkFolderItemRepositoryInterface $items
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
        if (!$goal->allowsSourceType(ActivityLearningSourceType::NOTE)) {
            return [];
        }

        $excludedProjectIds = array_map('strval', $goal->getExcludedProjectIds());
        $sources = [];
        $items = $this->items
            ->filterByWorkspace($goal->getWorkspace())
            ->filterByType(WorkFolderItemType::NOTE)
            ->createdBetween($start, $end)
            ->sortByCreated(SortDirection::DESC)
            ->setMaxResults(new MaxResults(max(1, $limit)));

        foreach ($items as $item) {
            $itemUser = $item->getUser();
            if ($itemUser === null || !$itemUser->getId()->equals($goal->getUser()->getId())) {
                continue;
            }

            $folder = $item->getFolder();
            $folderId = (string) $folder->getId();

            if (in_array($folderId, $excludedProjectIds, true)) {
                continue;
            }

            $text = trim($item->getTitle() . "\n" . (string) $item->getBody());

            if ($text === '') {
                continue;
            }

            $source = new ActivityLearningSourceEntity(
                $goal->getWorkspace(),
                $goal->getUser(),
                ActivityLearningSourceType::NOTE,
                $text,
                (string) $item->getId()
            );
            $source
                ->setSourceTitle($item->getTitle())
                ->setMetadata([
                    'project_id' => $folderId,
                    'project_name' => $folder->getName(),
                    'item_type' => $item->getType()->value,
                ]);

            $sources[] = $source;
        }

        return $sources;
    }
}
