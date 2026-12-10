<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Services\OperationalAlerts;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Lists or dismisses actionable operational alerts (webhooks, connectors, credits) for the current user. */
#[Route(path: '/operational-alerts', method: RequestMethod::GET)]
#[Route(path: '/operational-alerts/[uuid:id]/dismiss', method: RequestMethod::POST)]
final class OperationalAlertsRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private OperationalAlerts $alerts)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspaceId = (string) $workspace->getId();
        $userId = (string) $user->getId();
        $headers = ['Cache-Control' => 'no-store'];

        $alertId = $request->getAttribute('id');
        if (strtoupper($request->getMethod()) === 'POST' && is_string($alertId) && $alertId !== '') {
            $dismissed = $this->alerts->dismiss($alertId, $workspaceId, $userId);
            if ($dismissed === null) {
                return new JsonResponse(['code' => 'alert_not_found'], StatusCode::NOT_FOUND, $headers);
            }

            return new JsonResponse($dismissed, StatusCode::OK, $headers);
        }

        return new JsonResponse(['data' => $this->alerts->openForUser($workspaceId, $userId)], StatusCode::OK, $headers);
    }
}
