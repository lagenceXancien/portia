<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Infrastructure\Persistence\MissionStore;

/**
 * What Portia proposes for a process (08/11), read from what happened on the folders it ran on: a step
 * often skipped, often asked for, added by hand, coming back, late or stopping. Counted, never guessed:
 * nothing is said below two folders.
 */
class ProcessSuggestions
{
    private const MIN_RUNS = 2;

    public function __construct(private MissionStore $store)
    {
    }

    /** @return list<array{kind: string, node: string, text: string}> */
    public function forProcess(string $processId, string $workspaceId): array
    {
        $runs = array_values(array_filter(
            array_column($this->store->list(ProcessRuns::KIND, $workspaceId, null, 500), 'payload'),
            static fn (array $payload): bool => ($payload['process_id'] ?? '') === $processId,
        ));
        if (count($runs) < self::MIN_RUNS) {
            return [];
        }

        return [...self::byStep($runs), ...self::added($runs)];
    }

    /**
     * @return list<array{kind: string, node: string, text: string}>
     *
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    private static function byStep(array $runs): array
    {
        $said = [];
        foreach ($runs[0]['nodes'] as $nodeId => $node) {
            $reached = array_values(array_filter(array_map(
                static fn (array $run): ?array => $run['steps'][$nodeId] ?? null,
                $runs,
            )));
            $total = count($reached);
            if ($total < self::MIN_RUNS) {
                continue;
            }
            $label = (string) ($node['label'] ?? '') !== '' ? (string) $node['label'] : (string) $node['type'];
            $count = static fn (callable $test): int => count(array_filter($reached, $test));
            $words = [':step' => $label, ':total' => $total];
            $skipped = $count(static fn (array $step): bool => isset($step['skipped']));
            if (!empty($node['config']['optional']) && $skipped * 2 >= $total) {
                $said[] = ['kind' => 'skipped', 'node' => $nodeId, 'text' => __(
                    '“:step” was skipped in :count folders out of :total: take it out of the process?',
                    $words + [':count' => $skipped],
                )];
            }
            $asked = $count(static fn (array $step): bool => empty($step['not_asked']));
            if (!empty($node['config']['on_demand']) && $asked * 2 >= $total) {
                $said[] = ['kind' => 'asked', 'node' => $nodeId, 'text' => __(
                    '“:step” was asked for in :count folders out of :total: make it a usual step?',
                    $words + [':count' => $asked],
                )];
            }
            $back = $count(static fn (array $step): bool => (int) ($step['count'] ?? 1) > 1);
            if ($back * 3 >= $total && $back > 0) {
                $said[] = ['kind' => 'back', 'node' => $nodeId, 'text' => __(
                    '“:step” came back in :count folders out of :total: say better what is expected the first time?',
                    $words + [':count' => $back],
                )];
            }
            $due = (int) ($node['config']['due_days'] ?? 0);
            $late = $count(static fn (array $step): bool => $due > 0 && isset($step['ended_at'])
                && (int) $step['ended_at'] - (int) $step['started_at'] > 86400 * $due);
            if ($late * 2 >= $total && $late > 0) {
                $said[] = ['kind' => 'late', 'node' => $nodeId, 'text' => __(
                    '“:step” took longer than its :due days in :count folders out of :total: give it more time?',
                    $words + [':count' => $late, ':due' => $due],
                )];
            }
            $stopped = $count(static fn (array $step): bool => ($step['status'] ?? '') === 'blocked');
            if ($stopped >= self::MIN_RUNS) {
                $said[] = ['kind' => 'stopped', 'node' => $nodeId, 'text' => __(
                    '“:step” stopped the process in :count folders out of :total: look at who it is given to.',
                    $words + [':count' => $stopped],
                )];
            }
        }

        return $said;
    }

    /** Steps added by hand under the same name in several folders: worth drawing. */
    private static function added(array $runs): array
    {
        $seen = [];
        foreach ($runs as $run) {
            $names = [];
            foreach ($run['nodes'] as $node) {
                if (isset($node['added'])) {
                    $names[mb_strtolower(trim((string) $node['label']))] = (string) $node['label'];
                }
            }
            foreach ($names as $key => $name) {
                $seen[$key] = ['name' => $name, 'count' => ($seen[$key]['count'] ?? 0) + 1];
            }
        }
        $said = [];
        foreach ($seen as $one) {
            if ($one['count'] >= self::MIN_RUNS) {
                $said[] = ['kind' => 'added', 'node' => '', 'text' => __(
                    '“:step” was added by hand in :count folders: draw it in the process?',
                    [':step' => $one['name'], ':count' => $one['count']],
                )];
            }
        }

        return $said;
    }
}
