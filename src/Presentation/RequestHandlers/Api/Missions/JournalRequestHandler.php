<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use AgentWork\Application\AgentJournal;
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

/** The journal of what the person's Agents did, and « Undo » on what can be taken back. */
#[Route('/missions/journal', RequestMethod::GET)]
#[Route('/missions/[uuid:missionId]/operations/[uuid:operationId]/undo', RequestMethod::POST)]
final class JournalRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private AgentJournal $journal, private MissionAccess $access)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $query = $request->getQueryParams();
        $work = $request->getAttribute('missionId');
        $given = static fn (string $key): ?string => is_string($query[$key] ?? null) && $query[$key] !== ''
            ? $query[$key] : null;
        try {
            $this->access->member($workspace, $user);

            return new JsonResponse(is_string($work)
                ? $this->journal->undo($work, (string) $request->getAttribute('operationId'), $workspace, $user)
                : $this->journal->of($workspace, $user, $given('agent'), $given('before')));
        } catch (MissionException $error) {
            $said = ['code' => $error->reason, 'message' => $error->message()];

            return new JsonResponse($said, StatusCode::from($error->httpStatus));
        }
    }
}
