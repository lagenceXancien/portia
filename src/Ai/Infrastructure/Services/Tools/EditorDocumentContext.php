<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\Tools;

use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Visibility;
use Ai\Domain\Embedding\VectorSearchContextInterface;
use Billing\Domain\ValueObjects\CreditCount;
use Override;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderContextBuilder;
use WorkFolder\Domain\Exceptions\WorkFolderTaskNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

class EditorDocumentContext extends AbstractTool implements ToolInterface
{
    public const LOOKUP_KEY = 'editor_document_context';

    public function __construct(
        private LibraryItemRepositoryInterface $libraryItems,
        private WorkFolderTaskRepositoryInterface $tasks,
        private WorkFolderContextBuilder $workFolderContextBuilder
    ) {
    }

    #[Override]
    public function isEnabled(): bool
    {
        return true;
    }

    #[Override]
    public function getDescription(): string
    {
        return 'Retrieves the Markdown content of the Avatawork editor document linked to the current conversation.';
    }

    #[Override]
    public function getDefinitions(): array
    {
        return [
            'type' => 'object',
            'properties' => [],
        ];
    }

    #[Override]
    public function getSystemInstructions(): ?string
    {
        return 'An Avatawork editor document is linked to this conversation. If document context is enabled and the user asks to analyze, reuse, rewrite, continue, summarize, critique, translate, or compare the document, call the '
            . self::LOOKUP_KEY
            . ' tool first. Use the returned Markdown as context. When the document belongs to a work-folder task, treat the task document as the execution surface and return clean Markdown that the user can add to the task document with the editor insertion controls. Never modify the document silently; propose text in chat so the user can insert it, replace a selection, or copy it.';
    }

    #[Override]
    public function call(
        ConversationEntity $conversation,
        WorkspaceEntity $workspace,
        UserEntity $user,
        ?VectorSearchContextInterface $assistant = null,
        ?array $params = null,
    ): CallResponse {
        if ($conversation->getMeta('editor_document_context_enabled') === false) {
            return $this->response(['enabled' => false, 'content' => null]);
        }

        $documentId = $conversation->getMeta('editor_document_id');
        if (!is_string($documentId) || trim($documentId) === '') {
            return $this->response(['error' => 'No editor document is linked to this conversation.']);
        }

        try {
            $item = $this->libraryItems->ofId(new Id($documentId));
        } catch (LibraryItemNotFoundException) {
            return $this->response(['error' => 'The linked editor document could not be found.']);
        }

        if (
            !$item instanceof DocumentEntity
            || !$item->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            return $this->response(['error' => 'The linked editor document is not available in this workspace.']);
        }

        if (
            $item->getVisibility() === Visibility::PRIVATE
            && !$item->getUser()->getId()->equals($user->getId())
        ) {
            return $this->response(['error' => 'The linked editor document is private.']);
        }

        $payload = [
            'enabled' => true,
            'document_id' => (string) $item->getId(),
            'title' => $item->getTitle()->value,
            'markdown' => $item->getContent()->value,
            'editor_version' => $item->getEditorVersion(),
            'editor_updated_at' => $item->getEditorUpdatedAt()?->format(DATE_ATOM),
        ];

        $taskContext = $this->taskContext($item, $workspace);
        if ($taskContext !== null) {
            $payload['work_folder_task'] = $taskContext['task'];
            $payload['work_folder_context'] = $taskContext['folder_context'];
        }

        return $this->response($payload);
    }

    /**
     * @return null|array{task:array<string,mixed>,folder_context:array<string,mixed>}
     */
    private function taskContext(DocumentEntity $document, WorkspaceEntity $workspace): ?array
    {
        $taskId = $document->getMeta('work_folder_task_id');
        if (!is_string($taskId) || trim($taskId) === '') {
            return null;
        }

        try {
            $task = $this->tasks->ofId(new Id($taskId));
        } catch (WorkFolderTaskNotFoundException) {
            return null;
        }

        if (!$task->getFolder()->getWorkspace()->getId()->equals($workspace->getId())) {
            return null;
        }

        return [
            'task' => [
                'id' => (string) $task->getId(),
                'folder_id' => (string) $task->getFolder()->getId(),
                'document_id' => (string) $document->getId(),
                'title' => $task->getTitle(),
                'description' => $task->getDescription(),
                'status' => $task->getStatus()->value,
                'priority' => $task->getPriority()->value,
                'due_at' => $task->getDueAt()?->getTimestamp(),
                'remind_at' => $task->getRemindAt()?->getTimestamp(),
                'completed_at' => $task->getCompletedAt()?->getTimestamp(),
                'attached_objects' => $this->workFolderContextBuilder->taskLinksPayload($task),
            ],
            'folder_context' => $this->workFolderContextBuilder->build($task->getFolder()),
        ];
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function response(array $payload): CallResponse
    {
        $content = json_encode(
            $payload,
            JSON_PRETTY_PRINT
            | JSON_UNESCAPED_UNICODE
            | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return new CallResponse(
            $content === false ? '{"error":"Unable to encode editor document context."}' : $content,
            new CreditCount(0)
        );
    }
}
