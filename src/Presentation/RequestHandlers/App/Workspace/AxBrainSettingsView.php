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
 * AX Brain › Settings (AX Brain and SharePoint, lot 1): the owner connects
 * the organization, follows each SharePoint site and turns AX Brain on or
 * off for the workspace. The page reads its data from the API; the two
 * switches come with the view through `ax_brain`.
 */
#[Route(path: '/ax-brain', method: RequestMethod::GET)]
final class AxBrainSettingsView extends WorkspaceView implements RequestHandlerInterface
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

        return new ViewResponse('/templates/app/workspace/ax-brain.twig');
    }
}
