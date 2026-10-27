<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App\Workspace;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * AX Brain › Associate the folder tree (AX Brain and SharePoint, lot 3):
 * the owner reads the folders of a followed library, says what each level
 * is, previews, then has the folders created and bound. The library comes
 * from the query string (`?drive=`); the page reads everything else from
 * the API.
 */
#[Route(path: '/ax-brain/tree', method: RequestMethod::GET)]
final class AxBrainTreeView extends WorkspaceView implements RequestHandlerInterface
{
    public function __construct(private WorkspaceAccessControl $access)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $actor */
        $actor = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->access->denyUnlessGranted(Permission::WORKSPACE_OWNER, $actor, $workspace);
        if ($workspace->isPersonal()) {
            return new RedirectResponse('/app/workspace?knowledge=personal-unavailable');
        }
        $drive = $request->getQueryParams()['drive'] ?? null;

        return new ViewResponse('/templates/app/workspace/ax-brain-tree.twig', [
            'drive_id' => is_string($drive) && preg_match('/^[0-9a-f-]{36}$/i', $drive) === 1 ? $drive : null,
        ]);
    }
}
