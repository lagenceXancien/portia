<?php

declare(strict_types=1);

namespace WorkFolder\Application\Services;

use Access\Application\Services\WorkFolderClosureService;
use InvalidArgumentException;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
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

        if ($type === WorkFolderType::CLIENT && $parent !== null) {
            throw new InvalidArgumentException('A root work folder cannot have a parent in V1.');
        }

        if (
            $type === WorkFolderType::PROJECT
            && $parent
            && $parent->getType() !== WorkFolderType::CLIENT
        ) {
            throw new InvalidArgumentException('A project can only be attached to a client folder in V1.');
        }
    }
}
