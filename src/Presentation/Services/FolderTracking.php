<?php

declare(strict_types=1);

namespace Presentation\Services;

use Billing\Application\Services\CreditConsumption;
use DateTimeImmutable;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;

/**
 * The « Tracking » of a team or a client (trou n°10): every folder below it, however deep, that the viewer can read.
 * One row per direct child with its open, late and this week's tasks and this month's credits against its budget;
 * the late and this week's tasks; and how many open tasks each person holds. Read by the page and by Agents.
 */
class FolderTracking
{
    // ponytail: one pass over all the subtree's open tasks; page them if a team ever holds thousands.
    private const LIST = 20;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderTaskRepositoryInterface $tasks,
        private CreditConsumption $consumption,
        private WorkFolderAccessControl $access = new WorkFolderAccessControl(),
    ) {
    }

    /** @return array<string,mixed> */
    public function build(WorkFolderEntity $folder, UserEntity $viewer, ?DateTimeImmutable $now = null): array
    {
        $today = ($now ?? new DateTimeImmutable())->setTime(0, 0);
        $weekEnd = $today->modify('+7 days');
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $readable = $this->readable($folder, $viewer, $workspaceId);

        // Which direct child each readable folder belongs to: the row its tasks and credits go to.
        $rowOf = [];
        $rows = [];
        foreach ($readable as $child) {
            if ($child->getParent()?->getId()->equals($folder->getId()) !== true) {
                continue;
            }
            $rows[(string) $child->getId()] = $this->row($child);
            foreach ($this->consumption->folderTree($workspaceId, (string) $child->getId()) as $folderId) {
                $rowOf[$folderId] = (string) $child->getId();
            }
        }

        $late = [];
        $week = [];
        $people = [];
        $open = $this->tasks->filterByFolders(array_values($readable))->open();
        foreach ($open as $task) {
            $due = $task->getDueAt();
            $isLate = $due !== null && $due < $today;
            $isWeek = $due !== null && !$isLate && $due < $weekEnd;
            $row = $rowOf[(string) $task->getFolder()->getId()] ?? null;
            if ($row !== null) {
                $rows[$row]['open']++;
                $rows[$row]['late'] += (int) $isLate;
                $rows[$row]['week'] += (int) $isWeek;
            }
            if ($isLate) {
                $late[] = $task;
            } elseif ($isWeek) {
                $week[] = $task;
            }
            $person = $this->person($task);
            $people[$person['id']] ??= $person + ['open' => 0, 'late' => 0];
            $people[$person['id']]['open']++;
            $people[$person['id']]['late'] += (int) $isLate;
        }

        $credits = 0.0;
        foreach ($this->consumption->entries($workspaceId, ...CreditConsumption::period('month')) as $entry) {
            $entryFolder = (string) ($entry['folder_id'] ?? '');
            if (!isset($readable[$entryFolder])) {
                continue;
            }
            $credits += $entry['credits'];
            if (isset($rowOf[$entryFolder])) {
                $rows[$rowOf[$entryFolder]]['credits'] += $entry['credits'];
            }
        }

        usort($people, static fn (array $left, array $right): int => [$right['late'], $right['open']] <=> [$left['late'], $left['open']]);

        return [
            'rows' => array_values($rows),
            'totals' => [
                'open' => array_sum(array_column($people, 'open')),
                'late' => count($late),
                'week' => count($week),
                'credits' => round($credits, 2),
            ],
            'late' => $this->list($late),
            'week' => $this->list($week),
            'people' => array_values($people),
        ];
    }

    /** @return array<string,WorkFolderEntity> the folder and those below it the viewer can read, by id */
    private function readable(WorkFolderEntity $folder, UserEntity $viewer, string $workspaceId): array
    {
        $tree = array_flip($this->consumption->folderTree($workspaceId, (string) $folder->getId()));
        $readable = [];
        foreach ($this->folders->filterByWorkspace($folder->getWorkspace())->filterNotTrashed() as $candidate) {
            $candidateId = (string) $candidate->getId();
            if (isset($tree[$candidateId]) && $this->access->isGranted(Permission::WORK_FOLDER_READ, $viewer, $candidate)) {
                $readable[$candidateId] = $candidate;
            }
        }

        return $readable;
    }

    /** @return array<string,mixed> */
    private function row(WorkFolderEntity $child): array
    {
        return [
            'id' => (string) $child->getId(),
            'name' => $child->getName(),
            'type' => $child->getType()->value,
            'open' => 0,
            'late' => 0,
            'week' => 0,
            'credits' => 0.0,
            'budget' => $child->getMonthlyCreditBudget(),
        ];
    }

    /** @return array{id:string,name:string} */
    private function person(WorkFolderTaskEntity $task): array
    {
        $assignee = $task->getAssignee();
        if ($assignee === null) {
            return ['id' => '', 'name' => ''];
        }

        return [
            'id' => (string) $assignee->getId(),
            'name' => trim($assignee->getFirstName()->value . ' ' . $assignee->getLastName()->value),
        ];
    }

    /**
     * @param list<WorkFolderTaskEntity> $tasks
     * @return list<array<string,mixed>> the earliest due first
     */
    private function list(array $tasks): array
    {
        usort($tasks, static fn (WorkFolderTaskEntity $left, WorkFolderTaskEntity $right): int
            => $left->getDueAt()?->getTimestamp() <=> $right->getDueAt()?->getTimestamp());

        return array_map(fn (WorkFolderTaskEntity $task): array => [
            'id' => (string) $task->getId(),
            'title' => $task->getTitle(),
            'due_at' => $task->getDueAt()?->getTimestamp(),
            'priority' => $task->getPriority()->value,
            'folder_id' => (string) $task->getFolder()->getId(),
            'folder_name' => $task->getFolder()->getName(),
            'assignee' => $this->person($task)['name'],
        ], array_slice($tasks, 0, self::LIST));
    }
}
