<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\Resources\Api\WorkFolderResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Exceptions\WorkFolderNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/work-folders/[uuid:id]', method: RequestMethod::GET)]
class WorkFolderView extends AppView implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private \Presentation\Services\ChatModelDirectory $models,
        private \Presentation\Services\ChatFeatureGate $chat,
        #[Inject('option.features.visual_studio.is_enabled')]
        private bool $isVisualStudioEnabled = true,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        try {
            $folder = $this->folders->ofId(new Id($request->getAttribute('id')));
        } catch (WorkFolderNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if (
            !$user->isAdmin()
            && !$folder->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            throw new NotFoundException(param: 'id');
        }

        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $folder);

        // A team has no page of its own since lot 10 of « Projets »: its projects are a section of « Projets », where
        // « Gérer l'équipe » opens; its former address (breadcrumbs, search, Routine alerts, e-mails) leads there.
        if ($folder->getType() === WorkFolderType::TEAM) {
            return new RedirectResponse('/app/work-folders#team-' . $folder->getId());
        }

        return new ViewResponse('/templates/app/work-folder.twig', [
            'folder' => new WorkFolderResource($folder),
            'visual_studio_enabled' => $this->isVisualStudioAllowed($workspace),
            // Chantier 3, lot 3.1: an empty project starts with the Chat's own composer, which needs its catalogue.
            'chat_services' => $this->chat->isEnabledFor($workspace) ? $this->models->services($workspace) : [],
        ]);
    }

    private function isVisualStudioAllowed(WorkspaceEntity $workspace): bool
    {
        if (!$this->isVisualStudioEnabled) {
            return false;
        }

        $sub = $workspace->getSubscription();

        if (!$sub) {
            return true;
        }

        return $sub->getPlan()->getConfig()->visualStudio->isEnabled;
    }
}
