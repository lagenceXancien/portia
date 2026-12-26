<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use AgentWork\Application\AgentInitiative;
use AgentWork\Application\MissionService;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Chat\WorkflowThread;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Ai\Application\Services\Context\LocalTime;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\WorkFolderTaskResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Confier à un Agent » (lot 6, 25/12): a task given to an Agent as to a colleague. It works in the task's project, in
 * a conversation of the person who gave it; they tick the task themselves once they have seen the result.
 */
#[Route(path: '/[uuid:id]/entrust', method: RequestMethod::POST)]
class EntrustWorkFolderTaskRequestHandler extends WorkFolderTaskObjectsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderTaskRepositoryInterface $tasks,
        private AgentInitiative $initiative,
        private WorkflowThread $threads,
        private MissionStore $store,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'agent_id' => 'required|uuid',
            'credit_cap' => 'sometimes|nullable|numeric|min:1',
        ]);
        $task = $this->findTaskToUpdate($request, $this->tasks);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $payload = (object) $request->getParsedBody();
        $cap = $payload->credit_cap ?? null;
        $before = $task->getMetadata()['entrusted'] ?? [];
        $times = (int) ($before['times'] ?? 0);
        $conversation = $work = null;

        try {
            if ($this->isAtWork($before, (string) $workspace->getId())) {
                throw new MissionException('task_already_entrusted', 409);
            }
            $words = self::words($task);
            $conversation = $this->threads->ask($task->getTitle(), $words, $task->getFolder(), $user);
            // A second click finds the same work: the key only moves on once this one is kept on the task.
            $work = $this->initiative->start($workspace, $user, [
                'agent_id' => $payload->agent_id,
                'prompt' => $words,
                'sources' => [['type' => 'work_folder', 'id' => (string) $task->getFolder()->getId()]],
                'timezone' => $request->getHeaderLine(LocalTime::HEADER),
            ] + ($cap === null ? [] : ['credit_cap' => (float) $cap]), $conversation, $words, implode(':', [
                'task', $task->getId(), $times,
            ]));
        } catch (MissionException $error) {
            $said = ['code' => $error->reason, 'message' => $error->message()];

            return new JsonResponse($said, StatusCode::from($error->httpStatus));
        } finally {
            // Refused, or a second click on a work already started: no empty conversation stays behind.
            if ($conversation !== null && $conversation !== ($work['payload']['conversation_id'] ?? null)) {
                $this->threads->takeBack($conversation);
            }
        }

        $task->setMetadata(['entrusted' => [
            'mission_id' => $work['id'],
            'agent_id' => $payload->agent_id,
            'agent' => $work['payload']['configuration']['agent_label'] ?? 'Agent',
            'by' => (string) $user->getId(),
            'conversation_id' => $work['payload']['conversation_id'],
            'times' => $times + 1,
        ]] + ($task->getMetadata() ?? []));
        $task->setStatus(WorkFolderTaskStatus::IN_PROGRESS);
        $this->tasks->flush();

        return new JsonResponse(new WorkFolderTaskResource($task, $user));
    }

    /** @param array<string,mixed> $entrusted */
    private function isAtWork(array $entrusted, string $workspace): bool
    {
        try {
            $work = isset($entrusted['mission_id']) ? $this->store->get($entrusted['mission_id'], $workspace) : null;
        } catch (MissionException) {
            return false;
        }

        return $work !== null && in_array($work['status'], MissionService::LIVE, true);
    }

    private static function words(WorkFolderTaskEntity $task): string
    {
        $due = $task->getDueAt();

        return implode("\n\n", array_filter([
            $task->getTitle(),
            trim((string) $task->getDescription()),
            $due === null ? '' : __('Due :date', [':date' => $due->format('d/m/Y')]),
        ]));
    }
}
