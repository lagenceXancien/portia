<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/**
 * The SharePoint folder a work folder is bound to, for the folder's
 * Documents tab (AX Brain and SharePoint, lot 5), and whether this person
 * has linked a Microsoft account there: without it, the live files cannot
 * be read as them.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) the folder, its binding, the access checks and the identity
 */
#[Route(path: '/work-folders/[uuid:folder_id]/binding', method: RequestMethod::GET)]
final class ReadWorkFolderBindingRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $knowledge,
        private WorkFolderAccessControl $access,
        private WorkFolderRepositoryInterface $folders,
        private SharePointBindingRepositoryInterface $bindings,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $workspaceId = new Id((string) $request->getAttribute('workspace_id'));
        $this->knowledge->denyUnlessGranted(Permission::WORKSPACE_READ, $actor, (string) $workspaceId);
        $folder = $this->folders->ofId(new Id((string) $request->getAttribute('folder_id')));
        if (!$folder->getWorkspace()->getId()->equals($workspaceId)) {
            throw new NotFoundException();
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_READ, $actor, $folder);
        $binding = $this->bindings->findForWorkspaceWorkFolder($workspaceId, $folder);
        $identity = $binding === null ? null : $this->identities->findForWorkspaceConnectionAndUser(
            $workspaceId,
            $binding->getSite()->getConnection(),
            $actor,
        );

        return new JsonResponse([
            'binding' => $binding === null ? null : $this->describe($binding),
            'identity_linked' => $identity !== null && $identity->isActive(),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    /** @return array<string, mixed> */
    private function describe(SharePointBindingEntity $binding): array
    {
        return [
            'id' => (string) $binding->getId(),
            'state' => $binding->getState()->value,
            'display_path' => $binding->getDisplayPath(),
            'include_subfolders' => $binding->includesSubfolders(),
            'site_url' => $binding->getSite()->getWebUrl(),
            'library' => $binding->getDrive()->getDisplayName(),
        ];
    }
}
