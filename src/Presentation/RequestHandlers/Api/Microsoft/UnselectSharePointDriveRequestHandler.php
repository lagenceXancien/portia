<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\SharePoint\SharePointConnectionService;
use Microsoft\Application\SharePoint\SharePointLibraryInUseException;
use Microsoft\Domain\Repositories\SharePointDriveSelectionRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * DELETE /api/workspaces/{id}/microsoft/sites/{site}/drives/{drive}: the
 * owner stops following a library (AX Brain and SharePoint, lot 2). 409
 * `LIBRARY_IN_USE` while a folder is bound to it.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) a thin HTTP adapter: the
 * PSR interfaces, the route attributes and the two refusals make the count
 */
#[Route(path: '/sites/[uuid:site_id]/drives/[uuid:drive_id]', method: RequestMethod::DELETE)]
final class UnselectSharePointDriveRequestHandler extends MicrosoftWorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceKnowledgeAccessControl $access,
        private SharePointDriveSelectionRepositoryInterface $drives,
        private SharePointConnectionService $service,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $owner */
        $owner = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $owner,
            (string) $request->getAttribute('workspace_id'),
        );
        $driveId = new Id((string) $request->getAttribute('drive_id'));
        $siteId = new Id((string) $request->getAttribute('site_id'));
        $drive = $this->drives->findForWorkspaceAndId($workspace->getId(), $driveId);
        if ($drive === null || !$drive->getSite()->getId()->equals($siteId)) {
            throw new NotFoundException();
        }
        try {
            $this->service->unselectDrive($owner, $drive);
        } catch (SharePointLibraryInUseException $inUse) {
            throw new HttpException(
                'This library is used by a folder of the workspace. Unlink the folder first.',
                StatusCode::CONFLICT,
                'drive_id',
                $inUse,
                'LIBRARY_IN_USE',
            );
        }

        return new EmptyResponse();
    }
}
