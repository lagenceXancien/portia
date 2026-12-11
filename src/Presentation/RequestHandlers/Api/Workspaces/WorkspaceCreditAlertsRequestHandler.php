<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\WorkspaceCreditMonitor;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Reads or updates proactive credit-alert settings for the current workspace (owner-only, PR E).
 *
 *     GET /api/workspaces/{id}/credit-alerts
 *     PUT /api/workspaces/{id}/credit-alerts
 */
#[Route(path: '/[uuid:id]/credit-alerts', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/credit-alerts', method: RequestMethod::PUT)]
final class WorkspaceCreditAlertsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private WorkspaceCreditMonitor $monitor)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $targetId = (string) $request->getAttribute('id');

        if ((string) $workspace->getId() !== $targetId || (string) $workspace->getOwner()->getId() !== (string) $user->getId()) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        $headers = ['Cache-Control' => 'no-store'];

        if (strtoupper($request->getMethod()) === 'GET') {
            return new JsonResponse($this->monitor->getConfig($workspace), headers: $headers);
        }

        $body = $request->getParsedBody();
        $data = is_object($body) ? json_decode((string) json_encode($body), true) : (is_array($body) ? $body : []);
        if (!is_array($data)) {
            $data = [];
        }

        return new JsonResponse($this->monitor->saveConfig($workspace, $user, $data), headers: $headers);
    }
}
