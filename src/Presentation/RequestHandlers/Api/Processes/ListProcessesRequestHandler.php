<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use AgentWork\Application\AgentAudience;
use AgentWork\Application\AgentDefinitions;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessRuns;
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
        private ProcessRuns $runs,
        private AgentDefinitions $agents,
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

        // Lot 6 (09/11): where each one runs now, and when it was last launched.
        $figures = $this->runs->figures((string) $workspace->getId(), (string) $user->getId());
        $processes = array_map(
            static fn (array $process): array => $process + ($figures[$process['id']] ?? ['running' => 0, 'last_run_at' => null, 'for_me' => 0]),
            $this->templates->all((string) $workspace->getId(), $canManage, (string) $user->getId()),
        );

        return new JsonResponse([
            'data' => $processes,
            'can_manage' => $canManage,
            // Lot 5 (16/11): a process changes in the Chat, whose sheet only the owner of a shared workspace has.
            'can_change_in_chat' => $workspace->isShared() && $workspace->getOwner()->getId()->equals($user->getId()),
            // 11/11, lot 4: the editor and its chat offer the owner to make the Agent a process lacks.
            'can_make_agents' => $this->agents->mayMake($user, $workspace),
            'positions' => $this->audience->settings($workspace)['positions'] ?? [],
            'people' => array_values($people),
            'teams' => array_values(array_unique($teams)),
        ]);
    }
}
