<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use AgentWork\Application\AgentReminders;
use AgentWork\Application\MissionAccess;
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

/** The person's own reminders still to come, and « Cancel » on one of them. */
#[Route('/missions/reminders', RequestMethod::GET)]
#[Route('/missions/reminders/[uuid:reminderId]/cancel', RequestMethod::POST)]
final class RemindersRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private AgentReminders $reminders, private MissionAccess $access)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        [$space, $person] = [(string) $workspace->getId(), (string) $user->getId()];
        $id = $request->getAttribute('reminderId');
        try {
            $this->access->member($workspace, $user);

            return new JsonResponse(is_string($id)
                ? $this->reminders->cancel($space, $person, $id)
                : ['data' => $this->reminders->of($space, $person)]);
        } catch (MissionException $error) {
            $said = ['code' => $error->reason, 'message' => $error->message()];

            return new JsonResponse($said, StatusCode::from($error->httpStatus));
        }
    }
}
