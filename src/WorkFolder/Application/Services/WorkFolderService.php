<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use Access\Application\Services\WorkFolderClosureService;
use InvalidArgumentException;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderPlacement;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

class WorkFolderService
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private ?WorkFolderClosureService $closure = null,
    ) {
    }

    public function create(
        WorkspaceEntity $workspace,
        WorkFolderType $type,
        string $name,
        ?UserEntity $owner = null,
        ?string $summary = null,
        WorkFolderStatus $status = WorkFolderStatus::ACTIVE,
        ?WorkFolderEntity $parent = null,
        bool $flush = true
    ): WorkFolderEntity {
        $this->assertValidShape($workspace, $type, $parent);

        $folder = new WorkFolderEntity($workspace, $type, $name, $owner);
        $folder
            ->setStatus($status)
            ->setSummary($summary)
            ->setParent($parent);

        $this->folders->add($folder);

        if ($flush) {
            if ($this->closure !== null) {
                $this->closure->transactional(function () use ($folder): void {
                    $this->folders->flush();
                    $this->closure->register($folder);
                });
            } else {
                $this->folders->flush();
            }
        }

        return $folder;
    }

    /** A person's own project, found by its owner and name: renamed, a new one is made. */
    /**
     * The person's own project, made the first time. Found under a former name
     * (« My tasks », renamed « Personal » on 09/11), it takes the new one.
     *
     * @param list<string> $formerNames
     */
    public function ownProject(WorkspaceEntity $workspace, UserEntity $owner, string $name, array $formerNames = []): WorkFolderEntity
    {
        foreach ([$name, ...$formerNames] as $known) {
            $found = $this->folders
                ->filterByWorkspace($workspace)
                ->filterByType(WorkFolderType::PROJECT)
                ->filterByStatus(WorkFolderStatus::ACTIVE)
                ->filterNotTrashed()
                ->filterRoot()
                ->search($known);

            foreach ($found as $folder) {
                if ($folder->getName() !== $known || !$folder->getOwner()?->getId()->equals($owner->getId())) {
                    continue;
                }
                if ($known !== $name) {
                    $folder->setName($name);
                    $this->folders->flush();
                }

                return $folder;
            }
        }

        return $this->create($workspace, WorkFolderType::PROJECT, $name, $owner);
    }

    public function assertCanDelete(WorkFolderEntity $folder): void
    {
        if ($this->folders->filterByParent($folder)->count() > 0) {
            throw new InvalidArgumentException('A work folder with subfolders cannot be deleted.');
        }
    }

    /**
     * Registers folders created in a larger unit of work after its single
     * Doctrine flush. This keeps closure rows transactionally aligned without
     * forcing one flush per generated folder.
     */
    public function synchronizeHierarchy(WorkFolderEntity ...$folders): void
    {
        foreach ($folders as $folder) {
            $this->closure?->register($folder);
        }
    }

    private function assertValidShape(
        WorkspaceEntity $workspace,
        WorkFolderType $type,
        ?WorkFolderEntity $parent
    ): void {
        if ($parent && !$parent->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new InvalidArgumentException('The parent work folder is not in this workspace.');
        }

        if (!(new WorkFolderPlacement())->allows($type, $parent?->getType())) {
            throw new InvalidArgumentException($type === WorkFolderType::TEAM
                ? 'A team stays at the top of the workspace.'
                : 'A client folder sits at the top of the workspace or in a team.');
        }
    }
}
