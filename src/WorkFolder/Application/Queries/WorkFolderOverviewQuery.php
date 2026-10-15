<?php

declare(strict_types=1);

namespace WorkFolder\Application\Queries;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Throwable;
use User\Domain\Entities\UserEntity;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;
use VisualStudio\Domain\Repositories\VisualStudioProjectRepositoryInterface;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderContactRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderItemRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WorkFolderOverviewQuery
{
    private Connection $connection;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderItemRepositoryInterface $items,
        private WorkFolderLinkRepositoryInterface $links,
        private WorkFolderContactRepositoryInterface $contacts,
        private WorkFolderTaskRepositoryInterface $tasks,
        private VisualStudioProjectRepositoryInterface $visualStudioProjects,
        EntityManagerInterface $entityManager,
    ) {
        $this->connection = $entityManager->getConnection();
    }

    /**
     * @param null|list<Id> $visualProjectIds
     * @param null|list<Id> $workFolderIds
     */
    public function fetch(
        WorkFolderEntity $folder,
        UserEntity $viewer,
        int $limit = 20,
        ?array $visualProjectIds = null,
        ?array $workFolderIds = null,
    ): WorkFolderOverview {
        $limit = min(50, max(1, $limit));
        $empty = fn (): OverviewCollection => new OverviewCollection([], false, null);

        $itemPage = $folder->getType() === WorkFolderType::PROJECT
            ? $this->page(
                $this->items
                    ->filterByFolder($folder)
                    ->setMaxResults(new MaxResults($limit + 1))
                    ->recentFirst(),
                $limit,
            )
            : $empty();

        $folderLinkPage = $this->page(
            $this->links
                ->filterByFolder($folder)
                ->filterFolderLevel()
                ->setMaxResults(new MaxResults($limit + 1))
                ->recentFirst(),
            $limit,
        );

        $childFolders = $this->folders->filterByParent($folder);
        if ($workFolderIds !== null) {
            $childFolders = $childFolders->filterById($workFolderIds);
        }
        $childPage = $folder->getType() === WorkFolderType::CLIENT
            ? $this->page(
                $childFolders
                    ->sortByCreated(SortDirection::DESC)
                    ->setMaxResults(new MaxResults($limit + 1)),
                $limit,
            )
            : $empty();

        /** @var list<WorkFolderEntity> $children */
        $children = $childPage->data;
        $childCounts = $this->openTaskCounts($children);
        $childTaskPage = $children !== []
            ? $this->page(
                $this->tasks
                    ->filterByFolders($children)
                    ->open()
                    ->withOverviewRelations()
                    ->manualOrder()
                    ->setMaxResults(new MaxResults($limit + 1)),
                $limit,
            )
            : $empty();

        $parent = $folder->getParent();
        $siblingFolders = $parent !== null
            ? $this->folders->filterByParent($parent)
            : $this->folders->filterById([]);
        if ($workFolderIds !== null) {
            $siblingFolders = $siblingFolders->filterById($workFolderIds);
        }
        $siblingPage = $folder->getType() === WorkFolderType::PROJECT && $parent !== null
            ? $this->page(
                $siblingFolders
                    ->sortByName(SortDirection::ASC)
                    ->setMaxResults(new MaxResults($limit + 1)),
                $limit,
            )
            : $empty();

        $contactFolder = $folder->getType() === WorkFolderType::CLIENT ? $folder : $parent;
        $contactPage = $contactFolder !== null && $contactFolder->getType() === WorkFolderType::CLIENT
            ? $this->page(
                $this->contacts
                    ->filterByFolder($contactFolder)
                    ->setMaxResults(new MaxResults($limit + 1))
                    ->recentFirst(),
                $limit,
            )
            : $empty();

        $taskPage = $folder->getType() === WorkFolderType::PROJECT
            ? $this->page(
                $this->tasks
                    ->filterByFolder($folder)
                    ->withOverviewRelations()
                    ->manualOrder()
                    ->setMaxResults(new MaxResults($limit + 1)),
                $limit,
            )
            : $empty();

        /** @var list<WorkFolderTaskEntity> $visibleTasks */
        $visibleTasks = $taskPage->data;
        $taskLinks = $this->linksByTask($visibleTasks);

        $projectPage = $empty();
        if ($folder->getType() === WorkFolderType::PROJECT) {
            $projects = $this->visualStudioProjects
                ->filterByWorkspace($folder->getWorkspace())
                ->filterByWorkFolder($folder);
            $projects = $visualProjectIds !== null
                ? $projects->filterById($visualProjectIds)
                : $projects->filterByUser($viewer);
            $projects = $projects
                ->filterByStatus(VisualStudioProjectEntity::STATUS_ACTIVE)
                ->sortByUpdated(SortDirection::DESC)
                ->setMaxResults(new MaxResults($limit + 1));

            $projectPage = $this->page(
                (static function () use ($projects) {
                    foreach ($projects as $project) {
                        if (($project->getMetadata()['document_type'] ?? null) !== 'visual_studio_template') {
                            yield $project;
                        }
                    }
                })(),
                $limit,
            );
        }

        return new WorkFolderOverview(
            $itemPage,
            $folderLinkPage,
            $childPage,
            $childTaskPage,
            $siblingPage,
            $contactPage,
            $taskPage,
            $projectPage,
            $childCounts,
            $taskLinks,
        );
    }

    /**
     * @template T of object
     * @param iterable<T> $items
     * @return OverviewCollection<T>
     */
    private function page(iterable $items, int $limit): OverviewCollection
    {
        $page = [];
        foreach ($items as $item) {
            $page[] = $item;
            if (count($page) > $limit) {
                break;
            }
        }

        $hasMore = count($page) > $limit;
        if ($hasMore) {
            array_pop($page);
        }

        return new OverviewCollection(
            $page,
            $hasMore,
            $hasMore ? $this->opaqueCursor($limit) : null,
        );
    }

    /**
     * @param list<WorkFolderEntity> $children
     * @return array<string,int>
     */
    private function openTaskCounts(array $children): array
    {
        $counts = [];
        $ids = [];
        foreach ($children as $child) {
            $counts[(string) $child->getId()] = 0;
            $ids[] = $child->getId()->getValue()->getBytes();
        }

        if ($ids === []) {
            return $counts;
        }

        $rows = $this->connection->executeQuery(
            "SELECT folder_id, COUNT(*) AS total
             FROM work_folder_task
             WHERE folder_id IN (:ids)
             AND status NOT IN ('done', 'cancelled')
             GROUP BY folder_id",
            ['ids' => $ids],
            ['ids' => ArrayParameterType::BINARY],
        )->fetchAllAssociative();

        foreach ($rows as $row) {
            $id = $this->idFromBytes($row['folder_id'] ?? null);
            if ($id !== null && array_key_exists($id, $counts)) {
                $counts[$id] = (int) ($row['total'] ?? 0);
            }
        }

        return $counts;
    }

    /**
     * @param list<WorkFolderTaskEntity> $tasks
     * @return array<string,list<WorkFolderLinkEntity>>
     */
    private function linksByTask(array $tasks): array
    {
        $grouped = [];
        foreach ($tasks as $task) {
            $grouped[(string) $task->getId()] = [];
        }

        if ($tasks === []) {
            return $grouped;
        }

        foreach ($this->links->filterByTasks($tasks)->withOverviewRelations()->recentFirst() as $link) {
            $taskId = $link->getTask() ? (string) $link->getTask()->getId() : null;
            if ($taskId !== null && isset($grouped[$taskId])) {
                $grouped[$taskId][] = $link;
            }
        }

        return $grouped;
    }

    private function idFromBytes(mixed $bytes): ?string
    {
        if (!is_string($bytes) || $bytes === '') {
            return null;
        }

        try {
            return Uuid::fromBytes($bytes)->toString();
        } catch (Throwable) {
            return null;
        }
    }

    private function opaqueCursor(int $offset): string
    {
        return rtrim(strtr(base64_encode(json_encode([
            'v' => 1,
            'offset' => $offset,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }
}
