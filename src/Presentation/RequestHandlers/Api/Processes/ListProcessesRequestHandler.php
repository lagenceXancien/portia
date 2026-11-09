<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use AgentWork\Application\AgentAudience;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessTemplates;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The processes, whether the viewer may draw them, and who a block can be given to. */
#[Route(path: '/', method: RequestMethod::GET)]
final class ListProcessesRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessTemplates $templates,
        private WorkspaceAccessControl $access,
        private AgentAudience $audience,
        private WorkFolderRepositoryInterface $folders,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $people = [];
        foreach ([$workspace->getOwner(), ...$workspace->getUsers()] as $person) {
            $people[(string) $person->getId()] = [
                'id' => (string) $person->getId(),
                'name' => trim($person->getFirstName()->value . ' ' . $person->getLastName()->value),
            ];
        }

        // The teams a « Folder » block may put its folder in (08/11).
        $teams = [];
        foreach ($this->folders->filterByWorkspace($workspace)->filterByType(WorkFolderType::TEAM)->filterNotTrashed() as $team) {
            $teams[] = $team->getName();
        }
        sort($teams);

        // Their drafts (lot 5, 09/11) only for whoever draws them.
        $canManage = $this->access->canManageWorkspace($user, $workspace);

        return new JsonResponse([
            'data' => $this->templates->all((string) $workspace->getId(), $canManage),
            'can_manage' => $canManage,
            'positions' => $this->audience->settings($workspace)['positions'] ?? [],
            'people' => array_values($people),
            'teams' => array_values(array_unique($teams)),
        ]);
    }
}
