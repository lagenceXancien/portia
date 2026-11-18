<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessDryRun;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Tries a process on a folder without anything happening (lot 3, 15/11), then tells how the trial goes.
 * Whoever draws the processes tries them, on a folder they may read.
 */
#[Route(path: '/[uuid:id]/dry-run', method: RequestMethod::POST)]
#[Route(path: '/dry-runs/[uuid:trialId]', method: RequestMethod::GET)]
final class DryRunProcessRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessDryRun $trials,
        private WorkspaceAccessControl $access,
        private WorkFolderRepositoryInterface $folders,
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
        $trialId = $request->getAttribute('trialId');
        if (is_string($trialId) && $trialId !== '') {
            try {
                return new JsonResponse($this->trials->read($trialId, $workspace, $user));
            } catch (\Throwable) {
                throw new HttpException(statusCode: StatusCode::NOT_FOUND);
            }
        }
        $body = (array) $request->getParsedBody();
        $folder = $this->folders->ofId(new Id((string) ($body['folder_id'] ?? '')));
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $folder);

        return new JsonResponse($this->trials->start($workspace, $user, (string) $request->getAttribute('id'), $folder));
    }
}
