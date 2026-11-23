<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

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

/** Saves a process, new or edited: the workspace owner, and whoever the owner allowed (Yves, 20/11). */
#[Route(path: '/', method: RequestMethod::POST)]
final class SaveProcessRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessTemplates $templates,
        private \AgentWork\Application\AgentAudience $audience,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        if (!$this->audience->makesProcesses($workspace, $user)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
        $input = json_decode(json_encode($request->getParsedBody() ?? []), true);

        $saved = $this->templates->save((string) $workspace->getId(), (string) $user->getId(), (array) $input);

        return new JsonResponse($saved);
    }
}
