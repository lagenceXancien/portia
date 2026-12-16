<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Title;
use DateTime;
use DateTimeInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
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
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskPriority;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;

#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::POST)]
class UpdateWorkFolderTaskRequestHandler extends WorkFolderTaskObjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderTaskRepositoryInterface $tasks,
        private ?TaskAssignee $assignees = null,
        private ?TaskNotices $notices = null,
        private ?\AgentWork\Application\MissionSourceEvents $missionEvents = null,
        private ?\Presentation\Services\ProcessRuns $processes = null,
        private ?\AgentWork\Application\MissionWaits $waits = null,
        private ?\Ai\Domain\Repositories\LibraryItemRepositoryInterface $documents = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'sometimes|string|max:255',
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

        $task = $this->findTaskToUpdate($request, $this->tasks);
        $payload = (object) $request->getParsedBody();

        if (property_exists($payload, 'title') && $payload->title) {
            /** @var UserEntity $user */
            $user = $request->getAttribute(UserEntity::class);
            if (
                !(new LibraryItemReadPolicy())->isGranted(
                    $user,
                    $task->getDocument(),
                    $task->getFolder()->getWorkspace()
                )
            ) {
                throw new NotFoundException(param: 'id');
            }

            $task->setTitle($payload->title);
            $task->getDocument()->setTitle(new Title($payload->title));
        }

        if (property_exists($payload, 'description')) {
            $task->setDescription($payload->description ?: null);
        }

        $this->guardAgentApproval($task, $payload);
        $this->guardWrittenDocument($task, $payload);

        $wasDone = $task->getStatus() === WorkFolderTaskStatus::DONE;
        if (property_exists($payload, 'status') && $payload->status) {
            $task->setStatus(WorkFolderTaskStatus::from($payload->status));
        }

        if (property_exists($payload, 'priority') && $payload->priority) {
            $task->setPriority(WorkFolderTaskPriority::from($payload->priority));
        }

        if (property_exists($payload, 'due_at')) {
            $task->setDueAt($this->date($payload->due_at, 'due_at'));
        }

        if (property_exists($payload, 'remind_at')) {
            $task->setRemindAt($this->date($payload->remind_at, 'remind_at'));
        }

        $before = array_map(static fn (UserEntity $person): string => (string) $person->getId(), $task->getAssignees());
        if ($this->assignees !== null && property_exists($payload, 'assignee_ids')) {
            $task->setAssignees($this->assignees->resolveMany($payload->assignee_ids, $task->getFolder()));
        } elseif ($this->assignees !== null && property_exists($payload, 'assignee_id')) {
            $task->setAssignee($this->assignees->resolve($payload->assignee_id, $task->getFolder()));
        }

        if (property_exists($payload, 'sort_order')) {
            $task->setSortOrder((int) $payload->sort_order);
        }

        if (property_exists($payload, 'metadata')) {
            // The body comes as objects, the entity keeps arrays, as on creation (14/11: every update with
            // metadata failed, an Agent's task answered from its card among them).
            $task->setMetadata($payload->metadata === null ? null : json_decode((string) json_encode($payload->metadata), true));
        }

        $this->tasks->flush();

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        // A task just done starts the folder's routines that listen to it (trou n°12).
        if (!$wasDone && $task->getStatus() === WorkFolderTaskStatus::DONE) {
            $this->missionEvents?->taskCompleted($task);
        }
        // Only those just given it are told (several people on a task, 24/11).
        $added = array_values(array_filter(
            $task->getAssignees(),
            static fn (UserEntity $person): bool => !in_array((string) $person->getId(), $before, true),
        ));
        if ($added !== []) {
            $this->notices?->assigned($task, $user, $added);
        }
        // A process step's task done: its process moves on now, not at the next minute (trou n°13).
        $this->processes?->taskChanged($task);
        // An Agent waiting for it is woken at the next minute (lot 2, 14/11).
        $this->waits?->taskChanged($task);

        return new JsonResponse(new WorkFolderTaskResource($task, $user));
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

    /**
     * An approval an Agent asked for (lot 4 of « Processus par consigne », 14/11) is answered by the person asked,
     * with Approve or Refuse: no one closes it, gives it to someone else or rewrites its marks by hand.
     */
    private function guardAgentApproval(\WorkFolder\Domain\Entities\WorkFolderTaskEntity $task, object $payload): void
    {
        $metadata = $task->getMetadata() ?? [];
        if (!is_string($metadata['agent_mission'] ?? null) || ($metadata['process_kind'] ?? '') !== 'approval'
            || in_array($task->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true)) {
            return;
        }
        if (property_exists($payload, 'status') && in_array($payload->status, ['done', 'cancelled'], true)) {
            throw new ValidationException(__('Answer this approval with Approve or Refuse.'), 'status');
        }
        if (property_exists($payload, 'assignee_id') && (string) $payload->assignee_id !== (string) $task->getAssignee()?->getId()) {
            throw new ValidationException(__('Only the person asked answers this approval.'), 'assignee_id');
        }
        // Several people (24/11): an Agent's approval still belongs to the one person it asked.
        if (property_exists($payload, 'assignee_ids')) {
            $ids = array_map('strval', is_array($payload->assignee_ids) ? $payload->assignee_ids : []);
            if ($ids !== [(string) $task->getAssignee()?->getId()]) {
                throw new ValidationException(__('Only the person asked answers this approval.'), 'assignee_ids');
            }
        }
        if (property_exists($payload, 'metadata')) {
            throw new ValidationException(__('Only the person asked answers this approval.'), 'metadata');
        }
    }

    /** A « document » step made from a model (11/12) is not done while its page says nothing. */
    private function guardWrittenDocument(\WorkFolder\Domain\Entities\WorkFolderTaskEntity $task, object $payload): void
    {
        $metadata = $task->getMetadata() ?? [];
        if ($this->documents === null || ($payload->status ?? '') !== 'done' || $task->getStatus() === WorkFolderTaskStatus::DONE
            || ($metadata['process_kind'] ?? '') !== 'document' || !is_string($metadata['process_document_id'] ?? null)) {
            return;
        }
        try {
            $document = $this->documents->ofId(new \Shared\Domain\ValueObjects\Id($metadata['process_document_id']));
        } catch (Throwable) {
            return;
        }
        if (!\Presentation\Services\ProcessSteps::hasText($document)) {
            throw new ValidationException(__('Write the document before marking this step done.'), 'status');
        }
    }
}
