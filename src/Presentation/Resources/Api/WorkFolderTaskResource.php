<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Ai\Domain\Services\LibraryItemReadPolicy;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskPriority;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;

class WorkFolderTaskResource implements JsonSerializable
{
    use Traits\TwigResource;

    public function __construct(
        private WorkFolderTaskEntity $task,
        private ?UserEntity $viewer = null,
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $task = $this->task;
        $document = $task->getDocument();
        $documentIsReadable = $this->viewer !== null
            && (new LibraryItemReadPolicy())->isGranted(
                $this->viewer,
                $document,
                $task->getFolder()->getWorkspace()
            );

        return [
            'object' => 'work_folder_task',
            'id' => $task->getId(),
            'folder_id' => $task->getFolder()->getId(),
            'document_id' => $documentIsReadable ? $document->getId() : null,
            'document_href' => $documentIsReadable
                ? '/app/editor/' . (string) $document->getId()
                : null,
            'title' => $task->getTitle(),
            'description' => $task->getDescription(),
            'status' => $task->getStatus()->value,
            'status_label' => $this->statusLabel($task->getStatus()),
            'priority' => $task->getPriority()->value,
            'priority_label' => $this->priorityLabel($task->getPriority()),
            'due_at' => new DateTimeResource($task->getDueAt()),
            'remind_at' => new DateTimeResource($task->getRemindAt()),
            'completed_at' => new DateTimeResource($task->getCompletedAt()),
            'sort_order' => $task->getSortOrder(),
            'metadata' => $task->getMetadata(),
            'created_at' => new DateTimeResource($task->getCreatedAt()),
            'updated_at' => new DateTimeResource($task->getUpdatedAt()),
            'user' => $task->getUser() ? new UserResource($task->getUser()) : null,
        ];
    }

    private function statusLabel(WorkFolderTaskStatus $status): string
    {
        return match ($status) {
            WorkFolderTaskStatus::TODO => p__('input-value', 'À faire'),
            WorkFolderTaskStatus::IN_PROGRESS => p__('input-value', 'En cours'),
            WorkFolderTaskStatus::WAITING => p__('input-value', 'En attente'),
            WorkFolderTaskStatus::DONE => p__('input-value', 'Terminée'),
            WorkFolderTaskStatus::CANCELLED => p__('input-value', 'Annulée'),
        };
    }

    private function priorityLabel(WorkFolderTaskPriority $priority): string
    {
        return match ($priority) {
            WorkFolderTaskPriority::LOW => p__('input-value', 'Basse'),
            WorkFolderTaskPriority::NORMAL => p__('input-value', 'Normale'),
            WorkFolderTaskPriority::HIGH => p__('input-value', 'Haute'),
            WorkFolderTaskPriority::URGENT => p__('input-value', 'Urgente'),
        };
    }
}
