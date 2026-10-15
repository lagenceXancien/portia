<?php

declare(strict_types=1);

namespace WorkFolder\Application\Queries;

final readonly class WorkFolderOverview
{
    /**
     * @param array<string,int> $childOpenTaskCounts
     * @param array<string,list<\WorkFolder\Domain\Entities\WorkFolderLinkEntity>> $taskLinks
     */
    public function __construct(
        public OverviewCollection $items,
        public OverviewCollection $folderLinks,
        public OverviewCollection $children,
        public OverviewCollection $childOpenTasks,
        public OverviewCollection $siblings,
        public OverviewCollection $contacts,
        public OverviewCollection $tasks,
        public OverviewCollection $visualStudioProjects,
        public array $childOpenTaskCounts,
        public array $taskLinks,
    ) {
    }
}
