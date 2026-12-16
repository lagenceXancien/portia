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
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

/**
 * The computer folders a person filed in a project (24/11). Personal: each member sees only their own, since only
 * they can reach their computer. Filing a folder never widens what the computer allows: it must be authorized there.
 */
#[Path('/companion/projects')]
#[Route(path: '/[uuid:folder]/local-folders', method: RequestMethod::GET)]
#[Route(path: '/[uuid:folder]/local-folders', method: RequestMethod::POST)]
#[Route(path: '/[uuid:folder]/local-folders/[uuid:id]', method: RequestMethod::DELETE)]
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
}
