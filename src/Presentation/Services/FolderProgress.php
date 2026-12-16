<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * Where each folder of a list page stands (lot 4 of the redesign, 09/11/2026): the
 * process under way and how far it has gone, its open and late tasks, the people they are with.
 *
 * The tasks counted are the folder's own and those of its processes under way: a process launched
 * on a client puts its tasks in a project of its own (seen on screen, 09/11, a client row with a
 * process and no task). The client's other projects may be hidden from whoever reads the list, so
 * nothing else is summed from below.
 */
final class FolderProgress
{
    /** The kinds of step a run counts: the start, the end and the milestones are only marks. */
    private const MARKS = ['start', 'end', 'milestone'];

    private Connection $connection;

    public function __construct(
        private MissionStore $store,
        EntityManagerInterface $entityManager,
    ) {
        $this->connection = $entityManager->getConnection();
    }

    /**
     * @param list<WorkFolderEntity> $folders
     * @return array<string, array{run: ?array, tasks_count: int, late_tasks_count: int, people: list<array{id: string, name: string}>}>
     */
    public function forFolders(array $folders, string $workspaceId): array
    {
        return $this->forIds(array_map(static fn (WorkFolderEntity $folder): string => (string) $folder->getId(), $folders), $workspaceId);
    }

    /**
     * The same, from the folders' ids.
     *
     * @SuppressWarnings(PHPMD.StaticAccess)
     *
     * @param list<string> $ids
     * @return array<string, array{run: ?array, tasks_count: int, late_tasks_count: int, people: list<array{id: string, name: string}>}>
     */
    public function forIds(array $ids, string $workspaceId): array
    {
        $ids = array_values(array_filter($ids, static fn (string $value): bool => Uuid::isValid($value)));
        if ($ids === []) {
            return [];
        }
        $under = [];
        $runTasks = [];
        foreach ($this->store->underWay(ProcessRuns::KIND, $workspaceId, $ids) as $run) {
            // The latest started first: the one shown.
            $under[(string) $run['parent_id']] ??= self::progress($run);
            foreach (self::taskIds($run) as $taskId) {
                $runTasks[$taskId] = (string) $run['parent_id'];
            }
        }
        $tasks = $this->openTasks($ids, $runTasks);

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = [
                'run' => $under[$id] ?? null,
                'tasks_count' => $tasks[$id]['open'] ?? 0,
                'late_tasks_count' => $tasks[$id]['late'] ?? 0,
                'people' => self::busiest($tasks[$id]['people'] ?? []),
            ];
        }

        return $out;
    }

    /**
     * How far a run has gone: its steps done, how many in all, the one under way.
     *
     * @SuppressWarnings(PHPMD.StaticAccess)
     *
     * @return array{id: string, name: string, done: int, total: int, current: ?string, blocked: bool}
     */
    public static function progress(array $run): array
    {
        $payload = $run['payload'];
        $steps = (array) ($payload['steps'] ?? []);
        $done = 0;
        $total = 0;
        $current = null;
        foreach ((array) ($payload['nodes'] ?? []) as $node) {
            if (in_array($node['type'] ?? '', self::MARKS, true)) {
                continue;
            }
            $total++;
            $step = (array) ($steps[$node['id']] ?? []);
            $status = (string) ($step['status'] ?? '');
            if (in_array($status, ['done', 'skipped'], true) || !empty($step['not_asked'])) {
                $done++;
            }
            if ($current === null && in_array($status, ['active', 'blocked'], true)) {
                $current = (string) (ProcessSteps::filled($node, (array) ($payload['answers'] ?? []))['label'] ?? '');
            }
        }

        return [
            'id' => (string) $run['id'],
            'name' => (string) ($payload['name'] ?? ''),
            'done' => $done,
            'total' => $total,
            'current' => $current,
            'blocked' => ($run['status'] ?? '') === 'blocked',
        ];
    }

    /**
     * Where a step stands among the run's real steps, as « step 2 of 5 » (finishing pass, 10/11).
     *
     * @return array{process_step: int, process_steps: int, process_phase?: string}|array{}
     */
    public static function position(array $run, string $nodeId): array
    {
        $ids = [];
        $phase = '';
        foreach ((array) ($run['payload']['nodes'] ?? []) as $node) {
            if (!in_array($node['type'] ?? '', self::MARKS, true)) {
                $id = (string) ($node['id'] ?? '');
                $ids[] = $id;
                if ($id === $nodeId) {
                    $phase = trim((string) ($node['config']['phase'] ?? ''));
                }
            }
        }
        $place = array_search($nodeId, $ids, true);
        if ($place === false) {
            return [];
        }

        return ['process_step' => $place + 1, 'process_steps' => count($ids)]
            + ($phase !== '' ? ['process_phase' => $phase] : []);
    }

    /**
     * The tasks a run's steps opened.
     *
     * @return list<string>
     */
    public static function taskIds(array $run): array
    {
        $ids = [];
        foreach ((array) ($run['payload']['steps'] ?? []) as $step) {
            $ids = [...$ids, ...(array) ($step['task_ids'] ?? array_filter([$step['task_id'] ?? null]))];
        }

        return array_values(array_unique(array_filter(array_map('strval', $ids), [Uuid::class, 'isValid'])));
    }

    /**
     * The open tasks of each folder and of its processes under way: how many, how many late, who holds them.
     *
     * @param list<string> $ids
     * @param array<string, string> $runTasks a run's task => the folder the run is on
     * @return array<string, array{open: int, late: int, people: array<string, array{id: string, name: string, total: int}>}>
     */
    private function openTasks(array $ids, array $runTasks): array
    {
        $rows = $this->connection->executeQuery(
            'SELECT t.id, t.folder_id, t.due_at, u.id AS user_id, u.first_name, u.last_name'
            . ' FROM work_folder_task t LEFT JOIN user u ON u.id = t.assignee_id'
            . " WHERE (t.folder_id IN (:ids) OR t.id IN (:tasks)) AND t.status NOT IN ('done', 'cancelled')",
            ['ids' => self::bytes($ids), 'tasks' => self::bytes(array_keys($runTasks))],
            ['ids' => ArrayParameterType::BINARY, 'tasks' => ArrayParameterType::BINARY],
        )->fetchAllAssociative();

        $today = date('Y-m-d 00:00:00');
        $figures = [];
        foreach ($rows as $row) {
            $folder = Uuid::fromBytes($row['folder_id'])->toString();
            $owners = array_unique(array_filter([
                in_array($folder, $ids, true) ? $folder : null,
                $runTasks[Uuid::fromBytes($row['id'])->toString()] ?? null,
            ]));
            foreach ($owners as $owner) {
                $figures[$owner] = self::count($figures[$owner] ?? ['open' => 0, 'late' => 0, 'people' => []], $row, $today);
            }
        }

        return $figures;
    }

    /** One more open task in a folder's figures. */
    private static function count(array $figures, array $row, string $today): array
    {
        $figures['open']++;
        if ($row['due_at'] !== null && (string) $row['due_at'] < $today) {
            $figures['late']++;
        }
        if ($row['user_id'] !== null) {
            $user = Uuid::fromBytes($row['user_id'])->toString();
            $figures['people'][$user] ??= [
                'id' => $user, 'name' => trim($row['first_name'] . ' ' . $row['last_name']), 'total' => 0, 'late' => 0,
            ];
            $figures['people'][$user]['total']++;
            if ($row['due_at'] !== null && (string) $row['due_at'] < $today) {
                $figures['people'][$user]['late']++;
            }
        }

        return $figures;
    }

    /**
     * The people holding the most open tasks, three at most.
     *
     * @param array<string, array{id: string, name: string, total: int}> $people
     * @return list<array{id: string, name: string}>
     */
    private static function busiest(array $people): array
    {
        usort($people, static fn (array $one, array $other): int => $other['total'] <=> $one['total']);

        return array_map(
            static fn (array $person): array => ['id' => $person['id'], 'name' => $person['name']],
            array_slice($people, 0, 3),
        );
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private static function bytes(array $ids): array
    {
        return array_map(static fn (string $value): string => Uuid::fromString($value)->getBytes(), $ids);
    }
}
