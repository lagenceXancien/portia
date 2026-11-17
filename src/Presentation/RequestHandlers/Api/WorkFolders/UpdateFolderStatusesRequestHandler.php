<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Presentation\Services\FolderStatuses;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The statuses of the folders replaced (17/11), by a manager of the workspace, as the processes are:
 * `statuses` in their new order, `moves` where the folders of each removed status go (an id, or null for none).
 */
#[Route(path: '/work-folders/statuses', method: RequestMethod::PUT)]
final class UpdateFolderStatusesRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(
        private FolderStatuses $statuses,
        private WorkspaceAccessControl $access,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        if (!$this->access->canManageWorkspace($user, $workspace)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
        $body = $this->payload($request);
        $moves = array_map(
            static fn (mixed $target): ?string => $target === null || $target === '' ? null : (string) $target,
            (array) ($body['moves'] ?? []),
        );
        $statuses = $this->statuses->replace(
            (string) $workspace->getId(),
            array_filter((array) ($body['statuses'] ?? []), 'is_array'),
            $moves,
        );

        return new JsonResponse(['statuses' => $statuses, 'can_manage' => true]);
    }
}
