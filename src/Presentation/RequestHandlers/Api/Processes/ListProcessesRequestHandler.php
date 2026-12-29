<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use AgentWork\Application\AgentAudience;
use AgentWork\Application\AgentDefinitions;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Services\ProcessRuns;
use Presentation\Services\ProcessTemplates;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

/** The processes, whether the viewer may draw them, and who a block can be given to. */
#[Route(path: '/', method: RequestMethod::GET)]
final class ListProcessesRequestHandler extends ProcessesApi implements RequestHandlerInterface
{
    public function __construct(
        private ProcessTemplates $templates,
        private AgentAudience $audience,
        private WorkFolderRepositoryInterface $folders,
        private ProcessRuns $runs,
        private AgentDefinitions $agents,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $query = $request->getQueryParams();

        if ((string) ($query['launchable'] ?? '') === '1') {
            return $this->launchable($workspace, $user, $query);
        }

        $people = [];
        foreach ([$workspace->getOwner(), ...$workspace->getUsers()] as $person) {
            $people[(string) $person->getId()] = [
                'id' => (string) $person->getId(),
                'name' => trim($person->getFirstName()->value . ' ' . $person->getLastName()->value),
            ];
        }

        // The teams a « Folder » block may put its folder in (08/11).
        $teams = [];
        foreach ($this->folders->filterByWorkspace($workspace)->filterByType(WorkFolderType::TEAM)->filterNotTrashed() as $team) {
            $teams[] = $team->getName();
        }
        sort($teams);

        // Their drafts (lot 5, 09/11) only for whoever draws them.
        $canManage = $this->audience->makesProcesses($workspace, $user);

        // Lot 6 (09/11): where each one runs now, and when it was last launched.
        $figures = $this->runs->figures((string) $workspace->getId(), (string) $user->getId());
        $processes = array_map(
            fn (array $process): array => $process + [
                // Who may launch it from this page too (29/12).
                'launchable' => ($process['published'] ?? true) !== false
                    && $this->runs->mayOffer($process, $workspace, $user),
            ] + ($figures[$process['id']] ?? ['running' => 0, 'last_run_at' => null, 'for_me' => 0]),
            $this->templates->all((string) $workspace->getId(), $canManage, (string) $user->getId()),
        );

        return new JsonResponse([
            'data' => $processes,
            'can_manage' => $canManage,
            // Lot 5 (16/11): a process changes in the Chat, whose sheet the owner of a shared workspace has, and since
            // 20/11 whoever the owner allowed.
            'can_change_in_chat' => $workspace->isShared() && $canManage,
            // 11/11, lot 4: the editor and its chat offer the owner to make the Agent a process lacks.
            'can_make_agents' => $this->agents->mayMake($user, $workspace),
            'positions' => $this->audience->settings($workspace)['positions'] ?? [],
            'people' => array_values($people),
            'teams' => array_values(array_unique($teams)),
        ]);
    }

    /**
     * Launchable published processes for the Chat launcher (UX PR 5):
     * filtered by `mayOffer`, sorted by recency (`last_run_at DESC`, `running DESC`, `name ASC`),
     * searchable (`q` on name + description) and paginated cleanly to 100+ processes.
     *
     * @param array<string, mixed> $query
     */
    private function launchable(WorkspaceEntity $workspace, UserEntity $user, array $query): ResponseInterface
    {
        $wsId = (string) $workspace->getId();
        $me = (string) $user->getId();
        $search = trim((string) ($query['q'] ?? ''));
        $limit = max(1, min((int) ($query['limit'] ?? 30), 100));
        $offset = max(0, (int) ($query['offset'] ?? 0));

        $figures = $this->runs->figures($wsId, $me);
        $offered = [];
        foreach ($this->templates->all($wsId, false, '') as $process) {
            if (!$this->runs->mayOffer($process, $workspace, $user)) {
                continue;
            }
            $stats = $figures[$process['id']] ?? ['running' => 0, 'last_run_at' => null, 'for_me' => 0];
            $nodes = is_array($process['nodes'] ?? null) ? $process['nodes'] : [];
            $stepCount = count(array_filter(
                $nodes,
                static fn (mixed $node): bool => is_array($node) && !in_array((string) ($node['type'] ?? ''), ['start', 'end', 'milestone'], true),
            ));
            $offered[] = [
                'id' => (string) $process['id'],
                'name' => (string) ($process['name'] ?? ''),
                'description' => (string) ($process['description'] ?? ''),
                'step_count' => $stepCount,
                'running' => (int) ($stats['running'] ?? 0),
                'last_run_at' => $stats['last_run_at'] !== null ? (int) $stats['last_run_at'] : null,
            ];
        }

        usort($offered, static function (array $left, array $right): int {
            $recent = ($right['last_run_at'] ?? 0) <=> ($left['last_run_at'] ?? 0);
            if ($recent !== 0) {
                return $recent;
            }
            $active = $right['running'] <=> $left['running'];
            if ($active !== 0) {
                return $active;
            }

            return strcasecmp($left['name'], $right['name']);
        });

        $total = count($offered);
        $matched = $search === '' ? $offered : array_values(array_filter(
            $offered,
            static fn (array $item): bool => mb_stripos($item['name'], $search) !== false
                || mb_stripos($item['description'], $search) !== false,
        ));

        $filteredTotal = count($matched);
        $slice = array_slice($matched, $offset, $limit);

        return new JsonResponse([
            'data' => $slice,
            'total' => $total,
            'filtered_total' => $filteredTotal,
            'has_more' => ($offset + count($slice)) < $filteredTotal,
        ]);
    }
}
