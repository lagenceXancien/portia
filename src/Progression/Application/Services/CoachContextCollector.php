<?php

declare(strict_types=1);

namespace Progression\Application\Services;

use DateTimeInterface;
use Progression\Domain\Entities\ActivityLearningSourceEntity;
use Progression\Domain\Entities\LearningGoalEntity;
use Progression\Domain\ValueObjects\SensitivityLevel;

final class CoachContextCollector
{
    public function __construct(
        private ActivityLearningSourceService $sourceService,
        private WorkFolderTaskLearningSourceCollector $taskCollector,
        private WorkFolderItemLearningSourceCollector $itemCollector,
        private WorkFolderProjectLearningSourceCollector $projectCollector,
        private ConversationLearningSourceCollector $conversationCollector,
        private CoachDocumentLearningSourceCollector $documentCollector
    ) {
    }

    public function collect(
        LearningGoalEntity $goal,
        ?DateTimeInterface $periodStart = null,
        ?DateTimeInterface $periodEnd = null
    ): CoachContext {
        $sources = $this->mergeSources([
            ...$this->taskCollector->collect($goal, $periodStart, $periodEnd),
            ...$this->itemCollector->collect($goal, $periodStart, $periodEnd),
            ...$this->projectCollector->collect($goal, $periodStart, $periodEnd),
            ...$this->conversationCollector->collect($goal, $periodStart, $periodEnd),
            ...$this->documentCollector->collect($goal, $periodStart, $periodEnd),
            ...$this->sourceService->forGoal($goal, $periodStart, $periodEnd),
        ], $goal);

        return new CoachContext(
            $sources,
            $goal->getAllowedSourceTypes(),
            $this->sourceTypeCounts($sources),
            $periodStart,
            $periodEnd
        );
    }

    /**
     * @param list<ActivityLearningSourceEntity> $sources
     * @return list<ActivityLearningSourceEntity>
     */
    private function mergeSources(array $sources, LearningGoalEntity $goal): array
    {
        $seen = [];
        $merged = [];

        foreach ($sources as $source) {
            if (!$this->sourceAllowedForGoal($source, $goal)) {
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

    /**
     * @param list<ActivityLearningSourceEntity> $sources
     * @return array<string,int>
     */
    private function sourceTypeCounts(array $sources): array
    {
        $counts = [];
        foreach ($sources as $source) {
            $type = $source->getSourceType()->value;
            $counts[$type] = ($counts[$type] ?? 0) + 1;
        }

        ksort($counts);
        return $counts;
    }
}
