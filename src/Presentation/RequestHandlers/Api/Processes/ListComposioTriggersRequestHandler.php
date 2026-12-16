<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use Composio\Application\ComposioTriggerService;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lists native trigger types available for the current user's connected Composio apps (PR C).
 *
 *     GET /api/processes/composio-triggers
 */
#[Route(path: '/composio-triggers', method: RequestMethod::GET)]
final class ListComposioTriggersRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(private ComposioTriggerService $triggers)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        return new JsonResponse(
            $this->triggers->availableForUser($user, $workspace),
            headers: ['Cache-Control' => 'no-store'],
        );
    }
}
