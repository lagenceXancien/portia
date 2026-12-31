<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use AgentWork\Application\AgentAudience;
use Ai\Application\Services\Context\LocalTime;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessTemplates;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The hour a process on a date starts at (30/12), where the person who sets it is. */
#[Route(path: '/[uuid:id]/start-time', method: RequestMethod::PUT)]
final class ProcessStartTimeRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(private ProcessTemplates $templates, private AgentAudience $audience)
    {
    }

    /** @SuppressWarnings(PHPMD.StaticAccess) mayEdit is the processes' own rule */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspaceId = (string) $workspace->getId();
        $userId = (string) $user->getId();

        $row = $this->templates->get((string) $request->getAttribute('id'), $workspaceId, true);
        if (!ProcessTemplates::mayEdit($row, $userId, $this->audience->makesProcesses($workspace, $user))) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
        $starts = (array) ($row['payload']['starts'] ?? []);
        if (($starts['event'] ?? '') !== ProcessTemplates::SCHEDULE) {
            throw new HttpException(statusCode: StatusCode::CONFLICT);
        }

        return new JsonResponse($this->templates->updateStarts($row['id'], $workspaceId, $userId, [
            'time' => $this->payload($request)['time'] ?? '',
            'timezone' => $request->getHeaderLine(LocalTime::HEADER),
        ] + $starts));
    }
}
