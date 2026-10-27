<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSiteConnectionRepositoryInterface;
use Microsoft\Domain\ValueObjects\SharePointResourceState;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * Where « Ranger dans SharePoint » can put a file (AX Brain and
 * SharePoint, lot 6): the bound folders of the workspace this person may
 * edit, for an item that is not in a folder yet.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the connections, their sites, their bindings and the access
 */
#[Route(path: '/filing-targets', method: RequestMethod::GET)]
final class ListFilingTargetsRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $knowledge,
        private WorkFolderAccessControl $folders,
        private MicrosoftTenantConnectionRepositoryInterface $connections,
        private SharePointSiteConnectionRepositoryInterface $sites,
        private SharePointBindingRepositoryInterface $bindings,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspace = $this->knowledge->getGrantedWorkspace(
            Permission::WORKSPACE_READ,
            $actor,
            (string) $request->getAttribute('workspace_id'),
        );
        $targets = [];
        foreach ($this->connections->listForWorkspace($workspace->getId()) as $connection) {
            foreach ($this->sites->listForWorkspaceConnection($workspace->getId(), $connection) as $site) {
                foreach ($this->bindings->listForWorkspaceSite($workspace->getId(), $site->getId()) as $binding) {
                    if ($this->usable($binding, $actor)) {
                        $targets[] = $this->describe($binding);
                    }
                }
            }
        }
        usort(
            $targets,
            static fn (array $first, array $second): int => strcmp($first['folder_name'], $second['folder_name']),
        );

        return new JsonResponse(['data' => $targets], headers: ['Cache-Control' => 'no-store']);
    }

    private function usable(SharePointBindingEntity $binding, UserEntity $actor): bool
    {
        return $binding->getState() === SharePointResourceState::ACTIVE
            && $this->folders->isGranted(Permission::WORK_FOLDER_EDIT, $actor, $binding->getWorkFolder());
    }

    /** @return array<string, string> */
    private function describe(SharePointBindingEntity $binding): array
    {
        return [
            'binding_id' => (string) $binding->getId(),
            'work_folder_id' => (string) $binding->getWorkFolder()->getId(),
            'folder_name' => $binding->getWorkFolder()->getName(),
            'display_path' => $binding->getDisplayPath(),
            'library' => $binding->getDrive()->getDisplayName(),
        ];
    }
}
