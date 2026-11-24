<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\ExternalId;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use DateTime;
use DateTimeInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderTaskResource;
use Presentation\Services\TaskNotices;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskPriority;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateWorkFolderTaskRequestHandler extends WorkFolderTasksApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderTaskRepositoryInterface $tasks,
        private LibraryItemRepositoryInterface $documents,
        private EditorDocumentFormatter $formatter,
        private ?TaskAssignee $assignees = null,
        private ?TaskNotices $notices = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'required|string|max:255',
            'description' => 'sometimes|nullable|string',
            'status' => 'sometimes|string|in:todo,in_progress,waiting,done,cancelled',
            'priority' => 'sometimes|string|in:low,normal,high,urgent',
            'due_at' => 'sometimes|nullable|string',
            'remind_at' => 'sometimes|nullable|string',
            'assignee_id' => 'sometimes|nullable|uuid',
            'assignee_ids' => 'sometimes|array',
            'sort_order' => 'sometimes|integer',
            'metadata' => 'sometimes|array',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        $this->assertProjectFolder($folder);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (object) $request->getParsedBody();

        $description = property_exists($payload, 'description') ? ($payload->description ?: null) : null;
        $task = self::make($folder, $payload->title, $description, $user, $this->formatter);

        $task
            ->setStatus(property_exists($payload, 'status') && $payload->status
                ? WorkFolderTaskStatus::from($payload->status)
                : WorkFolderTaskStatus::TODO)
            ->setPriority(property_exists($payload, 'priority') && $payload->priority
                ? WorkFolderTaskPriority::from($payload->priority)
                : WorkFolderTaskPriority::NORMAL)
            ->setDueAt($this->date(property_exists($payload, 'due_at') ? $payload->due_at : null, 'due_at'))
            ->setRemindAt($this->date(property_exists($payload, 'remind_at') ? $payload->remind_at : null, 'remind_at'))
            ->setSortOrder(property_exists($payload, 'sort_order') ? (int) $payload->sort_order : 0)
            // The body comes as objects, the entity keeps arrays (lot 3, 30/10).
            ->setMetadata(property_exists($payload, 'metadata')
                ? json_decode((string) json_encode($payload->metadata), true)
                : null);
        if ($this->assignees !== null && property_exists($payload, 'assignee_ids')) {
            // Several people at once (24/11); none listed leaves it with its creator.
            $people = $this->assignees->resolveMany($payload->assignee_ids, $folder);
            if ($people !== []) {
                $task->setAssignees($people);
            }
        } elseif ($this->assignees !== null && property_exists($payload, 'assignee_id')) {
            $task->setAssignee($this->assignees->resolve($payload->assignee_id, $folder));
        }

        $this->documents->add($task->getDocument());
        $this->tasks->add($task)->flush();
        $this->notices?->assigned($task, $user);

        return new JsonResponse(new WorkFolderTaskResource($task, $user), StatusCode::CREATED);
    }

    /**
     * A task of a project and the page that keeps its notes, as « À faire » adds one; the AI's preparation of a new
     * project adds its tasks the same way (lot 9 of « Projets »). Neither is stored yet.
     */
    public static function make(
        WorkFolderEntity $folder,
        string $title,
        ?string $description,
        UserEntity $user,
        EditorDocumentFormatter $formatter
    ): WorkFolderTaskEntity {
        $document = new DocumentEntity(
            $folder->getWorkspace(),
            $user,
            new Model(null),
            new Title($title)
        );

        $content = trim((string) $description);
        $document->setContent(new Content($content));
        $document->setEditorValue($formatter->markdownToEditorValue($content));
        $document->setVisibility(Visibility::WORKSPACE);
        $document->setWorkFolder($folder);

        $task = new WorkFolderTaskEntity($folder, $title, $document, $user);
        $task->setDescription($description);

        $document->setExternalId(new ExternalId('work-folder-task:' . (string) $task->getId() . ':document'));
        $document
            ->addMeta('work_folder_id', (string) $folder->getId())
            ->addMeta('work_folder_name', $folder->getName())
            ->addMeta('work_folder_task_id', (string) $task->getId());

        if ($folder->getParent()) {
            $document
                ->addMeta('work_folder_parent_id', (string) $folder->getParent()->getId())
                ->addMeta('work_folder_parent_name', $folder->getParent()->getName());
        }

        return $task;
    }

    private function assertProjectFolder(WorkFolderEntity $folder): void
    {
        if ($folder->getType() !== WorkFolderType::PROJECT) {
            throw new ValidationException('Tasks can only be created inside a project folder.', 'folder_id');
        }
    }

    private function date(mixed $value, string $field): ?DateTimeInterface
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (is_numeric($value)) {
                return new DateTime('@' . (string) (int) $value);
            }

            return new DateTime((string) $value);
        } catch (Throwable $th) {
            throw new ValidationException('Invalid date.', $field, previous: $th);
        }
    }
}
