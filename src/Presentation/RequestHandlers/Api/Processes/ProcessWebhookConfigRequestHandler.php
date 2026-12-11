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

/**
 * Reads and updates a process's universal HTTP webhook trigger configuration (PR A):
 * destination mode (fixed folder vs auto-created project), auth mode (token / hmac / either),
 * deterministic JSON dot-path mapping, AI fallback toggle, and 1-click token/HMAC secret rotation.
 */
#[Route(path: '/[uuid:id]/webhook', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/webhook', method: RequestMethod::PUT)]
final class ProcessWebhookConfigRequestHandler extends ProcessesApi implements RequestHandlerInterface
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
        $canManage = $this->audience->makesProcesses($workspace, $user);
        if (!ProcessTemplates::mayEdit($row, (string) $user->getId(), $canManage)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $headers = ['Cache-Control' => 'no-store'];

        if (strtoupper($request->getMethod()) === 'GET') {
            return new JsonResponse($this->webhooks->config($processId, $workspaceId), StatusCode::OK, $headers);
        }

        $body = $this->payload($request);
        if ($body === []) {
            $raw = trim((string) $request->getBody());
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    throw new HttpException(statusCode: StatusCode::UNPROCESSABLE_ENTITY);
                }
                $body = $decoded;
            }
        }

        $action = is_scalar($body['action'] ?? null) ? (string) $body['action'] : '';
        if ($action === 'rotate_token') {
            $token = $this->webhooks->rotateToken($processId, $workspaceId, $user);
            return new JsonResponse(
                ['token' => $token] + $this->webhooks->config($processId, $workspaceId),
                StatusCode::OK,
                $headers,
            );
        }
        if ($action === 'rotate_hmac') {
            $secret = $this->webhooks->rotateHmacSecret($processId, $workspaceId, $user);
            return new JsonResponse(
                ['hmac_secret' => $secret] + $this->webhooks->config($processId, $workspaceId),
                StatusCode::OK,
                $headers,
            );
        }

        $enabled = array_key_exists('enabled', $body) ? (bool) $body['enabled'] : true;
        if (!$enabled) {
            $currentStarts = (array) ($row['payload']['starts'] ?? []);
            if (($currentStarts['event'] ?? '') === ProcessTemplates::CALL) {
                $this->templates->updateStarts($processId, $workspaceId, (string) $user->getId(), null);
            }
            return new JsonResponse($this->webhooks->config($processId, $workspaceId), StatusCode::OK, $headers);
        }

        $starts = [
            'event' => ProcessTemplates::CALL,
            'target_mode' => is_scalar($body['target_mode'] ?? null) ? (string) $body['target_mode'] : 'fixed',
            'on' => is_scalar($body['on'] ?? null) ? (string) $body['on'] : '',
            'project_name' => is_scalar($body['project_name'] ?? null) ? (string) $body['project_name'] : '',
            'auth_mode' => is_scalar($body['auth_mode'] ?? null) ? (string) $body['auth_mode'] : 'token',
            'mapping' => is_array($body['mapping'] ?? null) ? $body['mapping'] : [],
            'ai_fallback' => (bool) ($body['ai_fallback'] ?? false),
        ];

        $this->templates->updateStarts($processId, $workspaceId, (string) $user->getId(), $starts);

        return new JsonResponse($this->webhooks->config($processId, $workspaceId), StatusCode::OK, $headers);
    }
}
