<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessRuns;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/**
 * The workflows of a project (trou n°13): its runs, read by « À faire » and by the Chat's workflow card (lot 11 of
 * « Projets »: a project launches nothing, its workflows advance in the Chat).
 */
#[Route(path: '/[uuid:id]/processes', method: RequestMethod::GET)]
final class ListFolderProcessesRequestHandler extends WorkFolderTrackingApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private ProcessRuns $runs,
        private \AgentWork\Application\MissionPlans $plans,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_READ);
        $user = $request->getAttribute(UserEntity::class);

        // « ?under=1 » (18/12): the runs under way here and below, for the window that confirms a deletion.
        if (($request->getQueryParams()['under'] ?? '') === '1') {
            $live = $this->runs->liveUnder($folder);

            return new JsonResponse([
                'runs' => array_map($this->runs->view(...), $live),
                'agents_at_work' => $this->runs->agentsAtWork($live, $folder),
                'me' => (string) $user->getId(),
            ]);
        }

        return new JsonResponse([
            'runs' => $this->runs->ofFolder($folder, $user),
            'agents' => $this->plans->working($folder),
            'me' => (string) $user->getId(),
        ]);
    }
}
