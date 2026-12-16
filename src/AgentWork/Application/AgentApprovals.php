<?php

declare(strict_types=1);

namespace AgentWork\Application;

use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;

/**
 * An approval an Agent asked for (folder_request_approval), answered from its task or from the chat (essai 15/12):
 * one way to record it, so the Agent wakes the same.
 */
final class AgentApprovals
{
    public function __construct(
        private WorkFolderTaskRepositoryInterface $tasks,
        private ?MissionSourceEvents $missionEvents = null,
        private ?MissionWaits $waits = null,
    ) {
    }

    public static function isOpen(WorkFolderTaskEntity $task): bool
    {
        $metadata = $task->getMetadata() ?? [];

        return is_string($metadata['agent_mission'] ?? null) && ($metadata['process_kind'] ?? '') === 'approval'
            && in_array($task->getStatus(), [WorkFolderTaskStatus::TODO, WorkFolderTaskStatus::IN_PROGRESS, WorkFolderTaskStatus::WAITING], true);
    }

    /** @return list<WorkFolderTaskEntity> the open ones given to this person, in this project or below it */
    public function waitingFor(UserEntity $user, WorkFolderEntity $project): array
    {
        $found = [];
        foreach ($this->tasks->filterByWorkspace($project->getWorkspace())->filterByAssignee($user->getId())->open() as $task) {
            for ($folder = $task->getFolder(); $folder !== null && self::isOpen($task); $folder = $folder->getParent()) {
                if ($folder->getId()->equals($project->getId())) {
                    $found[] = $task;
                    break;
                }
            }
        }

        return $found;
    }

    public function decide(WorkFolderTaskEntity $task, UserEntity $user, bool $approve, string $reason): void
    {
        $task->setMetadata(($task->getMetadata() ?? []) + [
            'process_reason' => $reason,
            'process_by' => trim($user->getFirstName()->value . ' ' . $user->getLastName()->value),
        ])->setStatus($approve ? WorkFolderTaskStatus::DONE : WorkFolderTaskStatus::CANCELLED);
        $this->tasks->flush();
        if ($approve) {
            $this->missionEvents?->taskCompleted($task);
        }
        // The Agent that asked is woken with the answer (lot 2, 14/11).
        $this->waits?->taskChanged($task);
    }
}
