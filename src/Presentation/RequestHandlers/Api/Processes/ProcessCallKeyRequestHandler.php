<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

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

/** A new key for the process's call address (08/12, upgraded PR A), shown once; whoever may change the process makes it. */
#[Route(path: '/[uuid:id]/call-key', method: RequestMethod::POST)]
final class ProcessCallKeyRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessTemplates $templates,
        private ProcessWebhookService $webhooks,
        private \AgentWork\Application\AgentAudience $audience,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $processId = (string) $request->getAttribute('id');
        $row = $this->templates->get($processId, (string) $workspace->getId(), true);
        if (!ProcessTemplates::mayEdit($row, (string) $user->getId(), $this->audience->makesProcesses($workspace, $user))) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        return new JsonResponse(
            ['token' => $this->webhooks->rotateToken($processId, (string) $workspace->getId(), $user), 'path' => '/api/processes/' . $processId . '/call'],
            StatusCode::CREATED,
            ['Cache-Control' => 'no-store'],
        );
    }
}
