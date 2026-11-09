<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * Where each folder of a list page stands (lot 4 of the redesign, 09/11/2026): its stage, the
 * process under way and how far it has gone, its late tasks, the people its open tasks are with.
 * One grouped query per figure, whatever the number of folders on the page.
 *
 * The tasks counted are the folder's own (as its open tasks already are): a client's projects
 * may be hidden from whoever reads the list, so nothing is summed from below.
 */
final class FolderProgress
{
    /** The kinds of step a run counts: the start, the end and the milestones are only marks. */
    private const MARKS = ['start', 'end', 'milestone'];

    private Connection $connection;

    public function __construct(
        private MissionStore $store,
        private ProcessRuns $runs,
        EntityManagerInterface $entityManager,
    ) {
        $this->connection = $entityManager->getConnection();
    }

    /**
     * @param list<WorkFolderEntity> $folders
     * @return array<string, array{stage: ?string, run: ?array, late_tasks_count: int, people: list<array{id: string, name: string}>}>
     */
    public function forFolders(array $folders, string $workspaceId): array
    {
        if ($folders === []) {
            return [];
        }
        $ids = array_map(static fn (WorkFolderEntity $folder): string => (string) $folder->getId(), $folders);
        $stages = $this->runs->board($workspaceId)['folders'];
        $under = [];
        foreach ($this->store->underWay(ProcessRuns::KIND, $workspaceId, $ids) as $run) {
            // The latest started first: the one shown.
            $under[(string) $run['parent_id']] ??= self::progress($run);
        }
        $late = $this->lateCounts($ids);
        $people = $this->people($ids);

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = [
                'stage' => isset($stages[$id]['stage']) && $stages[$id]['stage'] !== '' ? (string) $stages[$id]['stage'] : null,
                'run' => $under[$id] ?? null,
                'late_tasks_count' => $late[$id] ?? 0,
                'people' => $people[$id] ?? [],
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
     * @param list<string> $ids
     * @return array<string, int>
     */
    private function lateCounts(array $ids): array
    {
        $rows = $this->connection->executeQuery(
            'SELECT folder_id, COUNT(*) AS total FROM work_folder_task'
            . " WHERE folder_id IN (:ids) AND status NOT IN ('done', 'cancelled')"
            . ' AND due_at IS NOT NULL AND due_at < :today GROUP BY folder_id',
            ['ids' => self::bytes($ids), 'today' => date('Y-m-d 00:00:00')],
            ['ids' => ArrayParameterType::BINARY],
        )->fetchAllAssociative();

        $late = [];
        foreach ($rows as $row) {
            $late[Uuid::fromBytes($row['folder_id'])->toString()] = (int) $row['total'];
        }

        return $late;
    }

    /**
     * The people the folder's open tasks are with, the busiest first, three at most.
     *
     * @param list<string> $ids
     * @return array<string, list<array{id: string, name: string}>>
     */
    private function people(array $ids): array
    {
        $rows = $this->connection->executeQuery(
            'SELECT t.folder_id, u.id, u.first_name, u.last_name, COUNT(*) AS total'
            . ' FROM work_folder_task t JOIN user u ON u.id = t.assignee_id'
            . " WHERE t.folder_id IN (:ids) AND t.status NOT IN ('done', 'cancelled')"
            . ' GROUP BY t.folder_id, u.id, u.first_name, u.last_name ORDER BY total DESC',
            ['ids' => self::bytes($ids)],
            ['ids' => ArrayParameterType::BINARY],
        )->fetchAllAssociative();

        $people = [];
        foreach ($rows as $row) {
            $folder = Uuid::fromBytes($row['folder_id'])->toString();
            if (count($people[$folder] ?? []) < 3) {
                $people[$folder][] = [
                    'id' => Uuid::fromBytes($row['id'])->toString(),
                    'name' => trim($row['first_name'] . ' ' . $row['last_name']),
                ];
            }
        }

        return $people;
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
