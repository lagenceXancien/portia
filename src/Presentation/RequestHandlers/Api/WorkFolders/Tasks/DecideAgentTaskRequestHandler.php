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
        private \AgentWork\Application\AgentApprovals $approvals,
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
        if (!\AgentWork\Application\AgentApprovals::isOpen($task)) {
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
        $this->approvals->decide($task, $user, $approve, $reason);

        return new JsonResponse(new WorkFolderTaskResource($task, $user));
    }
}
