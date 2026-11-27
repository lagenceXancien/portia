<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Write\SharePointFilingDestinations;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/**
 * The default SharePoint folder of a Projet (24/11): PUT points it at a
 * folder of a connected library, DELETE forgets it. Whoever may edit the
 * Projet may set it; it is only where « Ranger dans SharePoint » opens.
 */
#[Route(path: '/work-folders/[uuid:work_folder_id]/filing-default', method: RequestMethod::PUT)]
#[Route(path: '/work-folders/[uuid:work_folder_id]/filing-default', method: RequestMethod::DELETE)]
final class SetFilingDefaultRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkspaceKnowledgeAccessControl $knowledge,
        private WorkFolderAccessControl $folders,
        private WorkFolderRepositoryInterface $workFolders,
        private SharePointFilingDestinations $destinations,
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
        $folder = $this->folder((string) $request->getAttribute('work_folder_id'), $workspace->getId());
        $this->folders->denyUnlessGranted(Permission::WORK_FOLDER_EDIT, $actor, $folder->getRootProject() ?? $folder);
        if ($request->getMethod() === RequestMethod::DELETE->value) {
            $this->destinations->clearDefault($folder);

            return new EmptyResponse();
        }
        $this->validator->validateRequest($request, [
            'drive_id' => 'required|uuid',
            'folder_item_id' => 'required|string|min:1|max:255',
            'display_path' => 'required|string|max:1024',
        ]);
        /** @var object{drive_id: string, folder_item_id: string, display_path: string} $body */
        $body = $request->getParsedBody();
        $drive = $this->destinations->library($workspace, $actor, new Id($body->drive_id));
        if ($drive === null) {
            throw new UnprocessableEntityException('This SharePoint library is not available for filing.', 'drive_id');
        }
        $default = $this->destinations->setDefault($folder, $drive, $body->folder_item_id, $body->display_path);

        return new JsonResponse([
            'drive_id' => (string) $default->getDrive()->getId(),
            'folder_item_id' => $default->getFolderItemId(),
            'display_path' => $default->getDisplayPath(),
            'project_id' => (string) $default->getWorkFolder()->getId(),
        ], StatusCode::OK);
    }

    private function folder(string $id, Id $workspaceId): WorkFolderEntity
    {
        try {
            $folder = $this->workFolders->ofId(new Id($id));
        } catch (\Throwable) {
            throw new NotFoundException();
        }
        if (!$folder->getWorkspace()->getId()->equals($workspaceId)) {
            throw new NotFoundException();
        }

        return $folder;
    }
}
