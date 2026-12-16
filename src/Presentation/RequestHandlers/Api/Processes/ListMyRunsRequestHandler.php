<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use Access\Domain\ValueObjects\AccessPolicyMode;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessTemplates;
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
 * The Projects landing page & searchable runs drawer: returns priority-sorted live runs
 * (blocked first, then waits_for_me, then newest active) with true counts, search (q),
 * filter (all|blocked|waiting), and pagination (limit/offset/has_more) scaling to 1,000+ runs.
 */
#[Route(path: '/runs/mine', method: RequestMethod::GET)]
final class ListMyRunsRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessRuns $runs,
        private ProcessTemplates $templates,
        private WorkFolderRepositoryInterface $folders,
        private \AgentWork\Application\AgentAudience $audience,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $me = (string) $user->getId();
        $access = AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
            ? \Application::make(WorkFolderAccessControl::class)
            : new WorkFolderAccessControl();

        $query = $request->getQueryParams();
        $search = trim((string) ($query['q'] ?? ''));
        $filter = (string) ($query['filter'] ?? 'all');
        if (!in_array($filter, ['all', 'blocked', 'waiting'], true)) {
            $filter = 'all';
        }
        $limit = max(1, min((int) ($query['limit'] ?? 20), 100));
        $offset = max(0, (int) ($query['offset'] ?? 0));

        /** @var array<string, ?WorkFolderEntity> $folderCache */
        $folderCache = [];
        $readable = [];
        $blockedCount = 0;
        $waitingCount = 0;

        foreach ($this->runs->allMine((string) $workspace->getId(), $me) as $run) {
            $folderId = (string) ($run['payload']['folder_id'] ?? '');
            if ($folderId === '') {
                continue;
            }
            if (!array_key_exists($folderId, $folderCache)) {
                try {
                    $candidate = $this->folders->ofId(new Id($folderId));
                    $folderCache[$folderId] = (!$candidate->isTrashed() && $access->isGranted(Permission::WORK_FOLDER_READ, $user, $candidate))
                        ? $candidate
                        : null;
                } catch (Throwable) {
                    $folderCache[$folderId] = null;
                }
            }
            $folder = $folderCache[$folderId];
            if ($folder === null) {
                continue;
            }

            $isBlocked = ($run['status'] ?? '') === 'blocked';
            $waitsForMe = ProcessRuns::waitsFor($run, $me);
            if ($isBlocked) {
                $blockedCount++;
            } elseif ($waitsForMe) {
                $waitingCount++;
            }

            $readable[] = [
                'run' => $run,
                'folder' => $folder,
                'is_blocked' => $isBlocked,
                'waits_for_me' => $waitsForMe,
            ];
        }

        $total = count($readable);
        $matched = array_values(array_filter(
            $readable,
            static function (array $entry) use ($filter, $search): bool {
                if ($filter === 'blocked' && !$entry['is_blocked']) {
                    return false;
                }
                if ($filter === 'waiting' && ($entry['is_blocked'] || !$entry['waits_for_me'])) {
                    return false;
                }
                if ($search === '') {
                    return true;
                }
                $runName = (string) ($entry['run']['payload']['name'] ?? '');
                $projectName = $entry['folder']->getName();

                return mb_stripos($runName, $search) !== false || mb_stripos($projectName, $search) !== false;
            },
        ));

        $filteredTotal = count($matched);
        $slice = array_slice($matched, $offset, $limit);
        $hasMore = ($offset + count($slice)) < $filteredTotal;

        $runs = [];
        foreach ($slice as $entry) {
            $run = $entry['run'];
            $folder = $entry['folder'];
            $runs[] = $this->runs->view($run) + [
                'project' => ['id' => (string) $folder->getId(), 'name' => $folder->getName()],
                'waits_for_me' => $entry['waits_for_me'],
                // The client's answer waits for whoever launched (08/11): noted from the Chat.
                'client_waiting' => ($run['status'] ?? '') === 'active'
                    && ($run['payload']['launcher_id'] ?? '') === $me
                    && self::clientStepUnderWay($run),
            ];
        }

        $suggested = array_map(
            static fn (array $process): array => ['id' => $process['id'], 'name' => $process['name']],
            // Only those I may launch (20/11): a suggestion I could not follow would be a dead end.
            array_slice(array_values(array_filter(
                $this->templates->all((string) $workspace->getId()),
                fn (array $process): bool => $this->runs->mayOffer($process, $workspace, $user),
            )), 0, 2),
        );

        return new JsonResponse([
            'me' => $me,
            'runs' => $runs,
            'total' => $total,
            'blocked_count' => $blockedCount,
            'waiting_count' => $waitingCount,
            'filtered_total' => $filteredTotal,
            'has_more' => $hasMore,
            'suggested' => $suggested,
            'makes_processes' => $workspace->isShared() && $this->audience->makesProcesses($workspace, $user),
        ]);
    }

    private static function clientStepUnderWay(array $run): bool
    {
        foreach ((array) ($run['payload']['steps'] ?? []) as $nodeId => $step) {
            if (($step['status'] ?? '') === 'active' && ($run['payload']['nodes'][$nodeId]['type'] ?? '') === 'client') {
                return true;
            }
        }

        return false;
    }
}
