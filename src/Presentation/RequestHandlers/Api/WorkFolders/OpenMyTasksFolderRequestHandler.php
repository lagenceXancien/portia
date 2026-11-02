<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The person's own project, made the first time a task is put in it (Yves, 29/10).
 * It is found by its owner and its name: renamed, a new one is made.
 */
#[Route(path: '/my-tasks', method: RequestMethod::POST)]
class OpenMyTasksFolderRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderService $service,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['name' => 'required|string']);

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_EDIT, $request, $workspace);

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $name = (string) ((object) $request->getParsedBody())->name;

        $folder = $this->existing($workspace, $user, $name);
        if ($folder instanceof WorkFolderEntity) {
            return new JsonResponse(new WorkFolderResource($folder));
        }

        return new JsonResponse(
            new WorkFolderResource($this->service->create($workspace, WorkFolderType::PROJECT, $name, $user)),
            StatusCode::CREATED
        );
    }

    private function existing(WorkspaceEntity $workspace, UserEntity $user, string $name): ?WorkFolderEntity
    {
        $found = $this->folders
            ->filterByWorkspace($workspace)
            ->filterByType(WorkFolderType::PROJECT)
            ->filterByStatus(WorkFolderStatus::ACTIVE)
            ->filterNotTrashed()
            ->filterRoot()
            ->search($name);

        foreach ($found as $folder) {
            if ($folder->getName() === $name && $folder->getOwner()?->getId()->equals($user->getId())) {
                return $folder;
            }
        }

        return null;
    }
}
