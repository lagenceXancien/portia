<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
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
        private ?WorkspaceAccessControl $access = null,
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
        $readable = null;
        if ($enforced && $this->accessScope && $user instanceof UserEntity) {
            $ids = $this->accessScope->ids(ResourceType::WORK_FOLDER, $user, $workspace);
            $readable = array_flip(array_map('strval', $ids));
            $board['folders'] = array_intersect_key($board['folders'], $readable);
        }

        // The pipeline (10/11): each card says how far its process has gone, what is under way, who holds it.
        $figures = $this->progress?->forIds(array_map('strval', array_keys($board['folders'])), (string) $workspace->getId()) ?? [];
        foreach ($board['folders'] as $id => $where) {
            $board['folders'][$id] = $where + array_diff_key($figures[$id] ?? [], ['stage' => true, 'stage_at' => true]);
        }

        // The workload (11/11): the open tasks of each person over the folders shown, the most loaded first.
        $load = [];
        foreach ($board['folders'] as $id => $where) {
            foreach ((array) ($where['load'] ?? []) as $person) {
                $load[$person['id']] ??= ['id' => $person['id'], 'name' => $person['name'], 'open' => 0, 'late' => 0];
                $load[$person['id']]['open'] += (int) $person['total'];
                $load[$person['id']]['late'] += (int) ($person['late'] ?? 0);
            }
            unset($board['folders'][$id]['load']);
        }
        usort($load, static fn (array $one, array $other): int => $other['open'] <=> $one['open']);

        // Finishing pass (10/11): the clients with no stage say as much on their cards, when that column is shown.
        $others = [];
        if (($request->getQueryParams()['unstaged'] ?? '') === '1') {
            $clients = $this->progress?->clientIds((string) $workspace->getId()) ?? [];
            $unstaged = array_filter(
                array_diff($clients, array_map('strval', array_keys($board['folders']))),
                static fn (string $client): bool => $readable === null || isset($readable[$client]),
            );
            $others = $this->progress?->forIds(array_values($unstaged), (string) $workspace->getId()) ?? [];
        }

        return new JsonResponse([
            // 17/11: the managed statuses, with their colors and groups, so the board needs no second call.
            'stages' => $board['stages'], 'statuses' => $board['statuses'],
            'can_manage' => $user instanceof UserEntity && $this->access?->canManageWorkspace($user, $workspace) === true,
            'folders' => (object) $board['folders'], 'others' => (object) $others,
            'load' => array_slice($load, 0, 12),
        ]);
    }
}
