<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Access\Application\Services\ResourceTrashService;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class DeleteWorkFolderRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderService $service,
        private ?ResourceTrashService $trash = null,
        private ?\Presentation\Services\ProcessRuns $runs = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_DELETE);

        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            $actor = $request->getAttribute(\User\Domain\Entities\UserEntity::class);
            // One exception type less to know (18/12): this guard is outside the try below, nothing catches it.
            ($this->trash ?? throw new InvalidArgumentException('Resource trash service is unavailable.'))
                ->trash($actor, $folder);
            // Its runs under way wait with it (18/12).
            $paused = $this->runs?->pauseUnder($folder, $actor) ?? [];
        } else {
            try {
                $this->service->assertCanDelete($folder);
            } catch (InvalidArgumentException $th) {
                throw new ValidationException(
                    'This work folder cannot be deleted.',
                    'id',
                    previous: $th,
                );
            }
            $this->folders->remove($folder)->flush();
        }

        return new JsonResponse(['deleted' => true, 'paused_runs' => $paused ?? []]);
    }
}
