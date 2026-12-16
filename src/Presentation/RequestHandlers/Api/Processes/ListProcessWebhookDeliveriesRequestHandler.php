<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use AgentWork\Application\AgentAudience;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessTemplates;
use Presentation\Services\ProcessWebhookService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Lists the last 50 webhook deliveries received for a process (PR A). */
#[Route(path: '/[uuid:id]/webhook/deliveries', method: RequestMethod::GET)]
final class ListProcessWebhookDeliveriesRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessTemplates $templates,
        private ProcessWebhookService $webhooks,
        private AgentAudience $audience,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspaceId = (string) $workspace->getId();
        $processId = (string) $request->getAttribute('id');

        $row = $this->templates->get($processId, $workspaceId, true);
        if (!ProcessTemplates::mayEdit($row, (string) $user->getId(), $this->audience->makesProcesses($workspace, $user))) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $limit = (int) ($request->getQueryParams()['limit'] ?? ProcessWebhookService::MAX_DELIVERIES);

        return new JsonResponse(
            ['data' => $this->webhooks->deliveries($processId, $workspaceId, $limit)],
            StatusCode::OK,
            ['Cache-Control' => 'no-store'],
        );
    }
}
