<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use DomainException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphClientException;
use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Application\SharePoint\SharePointBrowserInterface;
use Microsoft\Application\Write\SharePointFilingDestinations;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * « Ranger dans SharePoint » (24/11): the folders of a connected library,
 * read with the person's own Microsoft account. SharePoint only answers
 * with what they may open, so a member never sees more than in SharePoint.
 */
#[Route(path: '/filing/drives/[uuid:drive_id]/folders', method: RequestMethod::GET)]
final class BrowseFilingFoldersRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $knowledge,
        private SharePointFilingDestinations $destinations,
        private MicrosoftWorkspaceIdentityRepositoryInterface $identities,
        private SharePointBrowserInterface $browser,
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
        $drive = $this->destinations->library($workspace, $actor, new Id((string) $request->getAttribute('drive_id')));
        if ($drive === null) {
            throw new NotFoundException();
        }
        $connection = $drive->getSite()->getConnection();
        $identity = $this->identities->findForWorkspaceConnectionAndUser($workspace->getId(), $connection, $actor);
        $clientId = $connection->getDelegatedClientId();
        if ($identity === null || !$identity->isActive() || $clientId === null) {
            throw new HttpException(
                'Link your Microsoft account in this workspace first.',
                StatusCode::CONFLICT,
                'drive_id',
                null,
                'DELEGATED_IDENTITY_REQUIRED',
            );
        }
        $context = new GraphSecurityContext(
            $workspace->getId(),
            $connection->getId(),
            $connection->getTenantId(),
            $clientId,
            GraphAccessMode::DELEGATED,
            'browse',
            $identity->getObjectId(),
        );
        $query = $request->getQueryParams();
        $parentId = is_string($query['parent_id'] ?? null) && $query['parent_id'] !== '' ? $query['parent_id'] : null;
        try {
            $page = $this->browser->children(
                $context,
                $drive,
                $parentId,
                is_string($query['continuation'] ?? null) ? $query['continuation'] : null,
                200,
            );
            $breadcrumbs = $this->browser->breadcrumbs($context, $drive, $parentId ?? (string) $drive->getRootItemId());
        } catch (GraphClientException | DomainException $error) {
            // Not found or refused by SharePoint: the person cannot open this folder.
            throw new HttpException(
                'You cannot open this SharePoint folder.',
                StatusCode::FORBIDDEN,
                'parent_id',
                $error,
                'SHAREPOINT_FOLDER_REFUSED',
            );
        }
        $folders = [];
        foreach ($page->items as $item) {
            if ($item->folder) {
                $folders[] = ['id' => $item->id, 'name' => $item->displayName];
            }
        }

        return new JsonResponse([
            'folder_id' => $parentId ?? $drive->getRootItemId(),
            'folders' => $folders,
            'breadcrumbs' => array_map(
                static fn ($item): array => ['id' => $item->id, 'name' => $item->displayName],
                $breadcrumbs,
            ),
            'continuation' => $page->continuation,
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
