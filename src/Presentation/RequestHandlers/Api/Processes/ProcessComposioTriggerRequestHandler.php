<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use AgentWork\Application\AgentAudience;
use Composio\Application\ComposioRequestException;
use Composio\Application\ComposioTriggerService;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessTemplates;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Reads, binds/updates, or removes a native Composio trigger on a process (PR C).
 *
 *     GET    /api/processes/{id}/composio-trigger
 *     PUT    /api/processes/{id}/composio-trigger
 *     DELETE /api/processes/{id}/composio-trigger
 */
#[Route(path: '/[uuid:id]/composio-trigger', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/composio-trigger', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/composio-trigger', method: RequestMethod::DELETE)]
final class ProcessComposioTriggerRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessTemplates $templates,
        private AgentAudience $audience,
        private ComposioTriggerService $triggers,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $processId = (string) $request->getAttribute('id');
        $workspaceId = (string) $workspace->getId();

        $row = $this->templates->get($processId, $workspaceId, true);
        if (!ProcessTemplates::mayEdit($row, (string) $user->getId(), $this->audience->makesProcesses($workspace, $user))) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $method = strtoupper($request->getMethod());
        $headers = ['Cache-Control' => 'no-store'];
        if ($method === 'GET') {
            return new JsonResponse([
                'trigger' => $this->triggers->getForProcess($processId, $workspaceId),
                'webhook_configured' => $this->triggers->isWebhookConfigured(),
            ], headers: $headers);
        }

        if ($method === 'DELETE') {
            $this->triggers->removeForProcess($processId, $workspaceId);
            return new EmptyResponse(headers: $headers);
        }

        $body = $request->getParsedBody();
        $data = is_object($body) ? json_decode((string) json_encode($body), true) : (is_array($body) ? $body : []);
        if (!is_array($data)) {
            $data = [];
        }

        try {
            $saved = $this->triggers->upsertForProcess(
                $processId,
                $workspaceId,
                $user,
                (string) ($data['toolkit'] ?? ''),
                (string) ($data['trigger_slug'] ?? ''),
                (string) ($data['trigger_name'] ?? ''),
                is_array($data['config'] ?? null) ? $data['config'] : [],
                ($data['enabled'] ?? true) !== false,
            );
        } catch (ComposioRequestException) {
            // The provider's own words are not for the person (12/12).
            return new JsonResponse(['message' => __('The trigger could not be saved. Check that this application is still connected, then try again.')], StatusCode::BAD_GATEWAY, $headers);
        }

        return new JsonResponse(['trigger' => $saved], headers: $headers);
    }
}
