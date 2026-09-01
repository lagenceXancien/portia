<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use DateTimeInterface;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\Repositories\ActivityLearningSourceRepositoryInterface;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\SensitivityLevel;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

class ActivityLearningSourceService
{
    public function __construct(
        private ActivityLearningSourceRepositoryInterface $sources
    ) {
    }

    public function create(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ActivityLearningSourceType $type,
        string $text,
        ?string $sourceId = null,
        ?string $title = null,
        SensitivityLevel $sensitivityLevel = SensitivityLevel::NORMAL,
        ?array $metadata = null
    ): ActivityLearningSourceEntity {
        $source = new ActivityLearningSourceEntity($workspace, $user, $type, $text, $sourceId);
        $source
            ->setSourceTitle($title)
            ->setSensitivityLevel($sensitivityLevel)
            ->setMetadata($metadata);

        $this->sources->add($source)->flush();

        return $source;
    }

    /**
     * @return array<ActivityLearningSourceEntity>
     */
    public function forGoal(
        LearningGoalEntity $goal,
        ?DateTimeInterface $start = null,
        ?DateTimeInterface $end = null,
        int $limit = 20
    ): array {
        $sources = $this->sources
            ->filterByWorkspace($goal->getWorkspace())
            ->filterByUser($goal->getUser())
            ->createdBetween($start, $end)
            ->excludeSensitivity(SensitivityLevel::PRIVATE)
            ->excludeSensitivity(SensitivityLevel::SENSITIVE)
            ->sortByCreated(SortDirection::DESC)
            ->setMaxResults(new MaxResults(max(1, $limit)));

        $excludedProjectIds = array_map('strval', $goal->getExcludedProjectIds());
        $items = [];

        foreach ($sources as $source) {
            if (!$goal->allowsSourceType($source->getSourceType())) {
                continue;
            }

            $metadata = $source->getMetadata();
            $projectId = isset($metadata['project_id']) ? (string) $metadata['project_id'] : null;

            if ($projectId && in_array($projectId, $excludedProjectIds, true)) {
                continue;
            }

            if ($source->getSourceType() === ActivityLearningSourceType::PROJECT
                && $source->getSourceId()
                && in_array($source->getSourceId(), $excludedProjectIds, true)
            ) {
                continue;
            }

            $items[] = $source;
        }

        return $items;
    }
}
