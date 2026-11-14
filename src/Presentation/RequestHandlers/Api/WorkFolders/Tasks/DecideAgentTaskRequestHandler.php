<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\WorkFolderTaskResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;

/**
 * An approval an Agent asked for (lot 1 of « Processus par consigne », 14/11): only the person it was given to
 * answers, once. Approved, it is done; refused, it is cancelled with the reason, as a process's approval.
 */
#[Route(path: '/[uuid:id]/decide', method: RequestMethod::POST)]
class DecideAgentTaskRequestHandler extends WorkFolderTaskObjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderTaskRepositoryInterface $tasks,
        private ?\AgentWork\Application\MissionSourceEvents $missionEvents = null,
        private ?\AgentWork\Application\MissionWaits $waits = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'approve' => 'required|boolean',
            'reason' => 'sometimes|nullable|string|max:1000',
        ]);
        $task = $this->findTaskToUpdate($request, $this->tasks);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $metadata = $task->getMetadata() ?? [];
        if (!is_string($metadata['agent_mission'] ?? null) || ($metadata['process_kind'] ?? '') !== 'approval'
            || !in_array($task->getStatus(), [WorkFolderTaskStatus::TODO, WorkFolderTaskStatus::IN_PROGRESS, WorkFolderTaskStatus::WAITING], true)) {
            throw new HttpException(__('This approval was already answered.'), StatusCode::CONFLICT);
        }
        if ($task->getAssignee()?->getId()->equals($user->getId()) !== true) {
            throw new HttpException(__('Only the person asked can answer.'), StatusCode::FORBIDDEN);
        }
        $payload = (array) $request->getParsedBody();
        $approve = filter_var($payload['approve'], FILTER_VALIDATE_BOOL);
        $reason = trim((string) ($payload['reason'] ?? ''));
        if (!$approve && $reason === '') {
            throw new ValidationException(__('Say why you refuse: the person who redoes the step will read it.'), 'reason');
        }
        $task->setMetadata($metadata + [
            'process_reason' => $reason,
            'process_by' => trim($user->getFirstName()->value . ' ' . $user->getLastName()->value),
        ])->setStatus($approve ? WorkFolderTaskStatus::DONE : WorkFolderTaskStatus::CANCELLED);
        $this->tasks->flush();
        if ($approve) {
            $this->missionEvents?->taskCompleted($task);
        }
        // The Agent that asked is woken with the answer (lot 2, 14/11).
        $this->waits?->taskChanged($task);

        return new JsonResponse(new WorkFolderTaskResource($task, $user));
    }
}
