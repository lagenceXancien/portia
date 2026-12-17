<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Companion;

use Companion\Infrastructure\CompanionStore;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Security\AuthenticationContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The computer folders a person filed in a project (24/11). Personal: each member sees only their own, since only
 * they can reach their computer. Filing a folder never widens what the computer allows: it must be authorized there.
 * A file of such a folder is imported into the project from here (PR 3), by whoever may add to the project.
 */
#[Path('/companion/projects')]
#[Route(path: '/[uuid:folder]/local-folders', method: RequestMethod::GET)]
#[Route(path: '/[uuid:folder]/local-folders', method: RequestMethod::POST)]
#[Route(path: '/[uuid:folder]/local-folders/[uuid:id]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:folder]/local-folders/[uuid:id]/imports', method: RequestMethod::POST)]
final class CompanionProjectFoldersRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(
        private CompanionStore $store,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderAccessControl $access,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $folderId = (string) $request->getAttribute('folder');
        $noStore = ['Cache-Control' => 'no-store'];

        try {
            $folder = $this->folders->ofId(new Id($folderId));
        } catch (Throwable) {
            return new JsonResponse(['message' => 'Project not found.'], StatusCode::NOT_FOUND);
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_READ, $user, $folder);

        if ($request->getMethod() === 'GET') {
            return new JsonResponse(['data' => $this->store->projectFolders($user, $folderId)], StatusCode::OK, $noStore);
        }

        if ($request->getMethod() === 'DELETE') {
            return $this->store->unfileFromProject($user, $folderId, (string) $request->getAttribute('id'))
                ? new EmptyResponse()
                : new JsonResponse(['message' => 'Folder not found.'], StatusCode::NOT_FOUND);
        }

        if (str_ends_with($request->getUri()->getPath(), '/imports')) {
            return $this->import($request, $user, $folder);
        }

        $payload = $this->payload($request);
        $filed = $this->store->fileInProject(
            $user,
            $folderId,
            is_string($payload['device_id'] ?? null) ? $payload['device_id'] : '',
            is_string($payload['path'] ?? null) ? $payload['path'] : '',
        );

        return match (true) {
            $filed === 'not_found' => new JsonResponse(['code' => 'not_found', 'message' => 'Computer not found.'], StatusCode::NOT_FOUND),
            is_string($filed) => new JsonResponse(
                ['code' => $filed, 'message' => __('This folder is not authorized on the computer yet.')],
                StatusCode::UNPROCESSABLE_ENTITY
            ),
            default => new JsonResponse($filed['folder'], $filed['created'] ? StatusCode::CREATED : StatusCode::OK, $noStore),
        };
    }

    /**
     * « Importer » on a file of a computer folder filed in the project: the computer is asked for it, and sends it to
     * CompanionImportRequestHandler. The page follows the action as any other it asked for (`/companion/requests/…`).
     */
    private function import(ServerRequestInterface $request, UserEntity $user, WorkFolderEntity $folder): ResponseInterface
    {
        // From the page only (Sana, 17/12): a stolen API key would copy whole files of the person's folders.
        $context = $request->getAttribute(AuthenticationContext::class);
        if (!$context instanceof AuthenticationContext || $context->method !== AuthenticationContext::COOKIE) {
            return new JsonResponse(
                ['code' => 'session_required', 'message' => 'An import is started from Portia, in the browser.'],
                StatusCode::FORBIDDEN
            );
        }
        $this->access->denyUnlessGranted(Permission::WORK_FOLDER_EDIT, $user, $folder);
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        if (!$workspace instanceof WorkspaceEntity || !$folder->getWorkspace()->getId()->equals($workspace->getId())) {
            return new JsonResponse(['message' => 'Project not found.'], StatusCode::NOT_FOUND);
        }
        $path = $this->payload($request)['path'] ?? null;
        $path = is_string($path) ? $path : '';
        $import = CompanionImportRequestHandler::import($path);
        if ($import === null) {
            return new JsonResponse(
                ['code' => 'unsupported', 'message' => __('Only images, videos and documents (PDF, Word, text) can be imported.')],
                StatusCode::UNPROCESSABLE_ENTITY
            );
        }
        $action = $this->store->requestImport(
            $workspace,
            $user,
            (string) $request->getAttribute('folder'),
            (string) $request->getAttribute('id'),
            $path,
            $import,
        );

        return match ($action) {
            'not_found' => new JsonResponse(['code' => 'not_found', 'message' => 'Folder not found.'], StatusCode::NOT_FOUND),
            'outside' => new JsonResponse(
                ['code' => 'outside', 'message' => __('This file is not in the folder of the project.')],
                StatusCode::UNPROCESSABLE_ENTITY
            ),
            default => new JsonResponse(['id' => $action['id'], 'max_bytes' => $import['max_bytes']], StatusCode::CREATED, ['Cache-Control' => 'no-store']),
        };
    }
}
