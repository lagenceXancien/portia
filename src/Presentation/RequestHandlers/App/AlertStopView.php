<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The e-mail's « Stop receiving these alerts » (trou n°9): one confirmation, then the person is out. */
#[Route(path: '/alerts/stop', method: RequestMethod::GET)]
class AlertStopView extends AppView implements RequestHandlerInterface
{
    public function __construct(
        private MissionStore $store,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();
        $routineId = (string) ($params['routine'] ?? '');

        return new ViewResponse('/templates/app/alert-stop.twig', [
            'target' => ['routine' => $routineId],
            'name' => $this->routineName($routineId, $request->getAttribute(WorkspaceEntity::class)),
        ]);
    }

    /** Named before the click (lot 4), read as the stop itself reads it: in the current workspace only. */
    private function routineName(string $routineId, ?WorkspaceEntity $workspace): string
    {
        if ($routineId === '' || $workspace === null) {
            return '';
        }
        try {
            $routine = $this->store->get($routineId, (string) $workspace->getId());
        } catch (Throwable) {
            return '';
        }

        return $routine['kind'] === 'trigger' ? (string) ($routine['payload']['label'] ?? '') : '';
    }
}
