<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use AgentWork\Application\MissionAccess;
use AgentWork\Application\MissionService;
use AgentWork\Domain\MissionException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Stop everything »: the person's own works, or with `everyone` all those of the workspace and its Routines, which
 * is its owner's to decide. Still answers when the Agents are turned off: a stop is never out of reach.
 */
#[Route('/missions/stop', RequestMethod::POST)]
final class StopEverythingRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private MissionService $missions, private MissionAccess $access)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $asked = (array) $request->getParsedBody();
        try {
            $this->access->member($workspace, $user);
            if (($asked['everyone'] ?? false) !== true) {
                return new JsonResponse($this->missions->stopOwn($workspace, $user));
            }
            if (!$workspace->getOwner()->getId()->equals($user->getId())) {
                throw new MissionException('workspace_owner_required', 403);
            }

            return new JsonResponse($this->missions->stopWorkspace($workspace, $user));
        } catch (MissionException $error) {
            $said = ['code' => $error->reason, 'message' => $error->message()];

            return new JsonResponse($said, StatusCode::from($error->httpStatus));
        }
    }
}
