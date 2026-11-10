<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Presentation\Services\FolderProgress;
use Presentation\Services\ProcessRuns;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The board of the folders by stage (08/11): the stages the processes set, in their order, and where each
 * folder the viewer may read stands. The page puts names on the folders from the list it already has.
 */
#[Route(path: '/work-folders/stages', method: RequestMethod::GET)]
final class ListFolderStagesRequestHandler extends Api implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function __construct(
        private ProcessRuns $runs,
        private ?AccessQueryScope $accessScope = null,
        private ?FolderProgress $progress = null,
    ) {
    }

    /** @SuppressWarnings(PHPMD.StaticAccess) the access mode is read the way every folder list reads it */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request, $workspace);
        $board = $this->runs->board((string) $workspace->getId());
        $user = $request->getAttribute(UserEntity::class);
        $enforced = AccessPolicyMode::current() === AccessPolicyMode::ENFORCE;
        if ($enforced && $this->accessScope && $user instanceof UserEntity) {
            $readable = array_map('strval', $this->accessScope->ids(ResourceType::WORK_FOLDER, $user, $workspace));
            $board['folders'] = array_intersect_key($board['folders'], array_flip($readable));
        }

        // The pipeline (10/11): each card says how far its process has gone, what is under way, who holds it.
        $figures = $this->progress?->forIds(array_map('strval', array_keys($board['folders'])), (string) $workspace->getId()) ?? [];
        foreach ($board['folders'] as $id => $where) {
            $board['folders'][$id] = $where + array_diff_key($figures[$id] ?? [], ['stage' => true]);
        }

        return new JsonResponse(['stages' => $board['stages'], 'folders' => (object) $board['folders']]);
    }
}
