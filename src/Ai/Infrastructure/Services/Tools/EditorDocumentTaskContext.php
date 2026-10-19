<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Application\Services\AiContextAccessService;
use Ai\Domain\Entities\DocumentEntity;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderContextBuilder;
use WorkFolder\Domain\Exceptions\WorkFolderTaskNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

final class EditorDocumentTaskContext
{
    public function __construct(
        private WorkFolderTaskRepositoryInterface $tasks,
        private WorkFolderContextBuilder $contextBuilder,
        private AiContextAccessService $contextAccess,
    ) {
    }

    public function canReadDocument(
        UserEntity $user,
        WorkspaceEntity $workspace,
        DocumentEntity $document,
    ): bool {
        return $this->contextAccess->canReadLibraryItem($user, $workspace, $document);
    }

    /**
     * @return null|array{task:array<string,mixed>,folder_context:array<string,mixed>}
     */
    public function resolve(
        DocumentEntity $document,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): ?array {
        $taskId = $document->getMeta('work_folder_task_id');
        if (!is_string($taskId) || trim($taskId) === '') {
            return null;
        }

        try {
            $task = $this->tasks->ofId(new Id($taskId));
        } catch (WorkFolderTaskNotFoundException) {
            return null;
        }

        $folder = $task->getFolder();
        if (!$this->contextAccess->canReadWorkFolder($user, $workspace, $folder)) {
            return null;
        }

        return [
            'task' => [
                'id' => (string) $task->getId(),
                'folder_id' => (string) $folder->getId(),
                'document_id' => (string) $document->getId(),
                'title' => $task->getTitle(),
                'description' => $task->getDescription(),
                'status' => $task->getStatus()->value,
                'priority' => $task->getPriority()->value,
                'due_at' => $task->getDueAt()?->getTimestamp(),
                'remind_at' => $task->getRemindAt()?->getTimestamp(),
                'completed_at' => $task->getCompletedAt()?->getTimestamp(),
                'attached_objects' => $this->contextBuilder->taskLinksPayload(
                    $task,
                    $user,
                ),
            ],
            'folder_context' => $this->contextBuilder->build($folder, $user),
        ];
    }
}
