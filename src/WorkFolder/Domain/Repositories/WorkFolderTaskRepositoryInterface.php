<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Repositories;

use DateTimeInterface;
use Shared\Domain\Repositories\RepositoryInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Exceptions\WorkFolderTaskNotFoundException;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use Workspace\Domain\Entities\WorkspaceEntity;

interface WorkFolderTaskRepositoryInterface extends RepositoryInterface
{
    public function add(WorkFolderTaskEntity $task): static;

    public function remove(WorkFolderTaskEntity $task): static;

    /**
     * @throws WorkFolderTaskNotFoundException
     */
    public function ofId(Id $id): WorkFolderTaskEntity;

    public function filterByFolder(WorkFolderEntity $folder): static;

    /** @param list<WorkFolderEntity> $folders */
    public function filterByFolders(array $folders): static;

    public function filterByWorkspace(WorkspaceEntity $workspace): static;

    public function filterByStatus(WorkFolderTaskStatus $status): static;

    /** The tasks someone must do (trou n°8). */
    public function filterByAssignee(Id $userId): static;

    /** The tasks someone created (« I'm waiting on others », 09/11). */
    public function filterByCreator(Id $userId): static;

    /** The tasks created from a meeting (lot 3, 30/10): metadata.meeting_id. */
    public function filterByMeeting(string $meetingId): static;

    public function withOverviewRelations(): static;

    public function createdBetween(?DateTimeInterface $start, ?DateTimeInterface $end): static;

    public function sortByCreated(SortDirection $dir): static;

    public function open(): static;

    public function dueFirst(): static;

    public function manualOrder(): static;
}
