<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessSuggestions;
use Presentation\Services\ProcessTemplates;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/** What Portia proposes for a process (08/11), from the folders it ran on. */
#[Route(path: '/[uuid:id]/suggestions', method: RequestMethod::GET)]
final class ProcessSuggestionsRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessTemplates $templates,
        private ProcessSuggestions $suggestions,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $workspaceId = (string) $workspace->getId();
        $process = $this->templates->get((string) $request->getAttribute('id'), $workspaceId);

        return new JsonResponse(['data' => $this->suggestions->forProcess((string) $process['id'], $workspaceId)]);
    }
}
