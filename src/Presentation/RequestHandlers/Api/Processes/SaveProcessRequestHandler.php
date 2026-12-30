<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use AgentWork\Application\ProcessSheetCheck;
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

/** Saves a process, new or edited: the workspace owner, and whoever the owner allowed (Yves, 20/11). */
#[Route(path: '/', method: RequestMethod::POST)]
final class SaveProcessRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessTemplates $templates,
        private \AgentWork\Application\AgentAudience $audience,
        private ProcessSheetCheck $check,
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
        if (is_array($input['starts'] ?? null)) {
            $input['starts'] += ['timezone' => $request->getHeaderLine(LocalTime::HEADER)];
        }
        // The same rule as the Chat's sheet (28/12): only the Agents open to this person.
        $this->check->assertAgents($workspace, $user, (array) $input);

        $saved = $this->templates->save((string) $workspace->getId(), (string) $user->getId(), (array) $input);

        return new JsonResponse($saved);
    }
}
