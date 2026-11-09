<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Resources\Api\WorkFolderResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Application\Services\WorkFolderService;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The person's own project, made the first time a task is put in it (Yves, 29/10). */
#[Path('/work-folders')]
#[Route(path: '/my-tasks', method: RequestMethod::POST)]
class OpenMyTasksFolderRequestHandler extends Api implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function __construct(
        private Validator $validator,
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
        $body = (object) $request->getParsedBody();
        $name = (string) $body->name;
        // The names it had before (« My tasks » until 09/11): that folder is kept and renamed.
        $former = array_values(array_filter(array_map('strval', (array) ($body->former ?? [])), static fn (string $one): bool => trim($one) !== ''));

        return new JsonResponse(new WorkFolderResource($this->service->ownProject($workspace, $user, $name, array_slice($former, 0, 5))));
    }
}
