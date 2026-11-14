<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Infrastructure\Persistence\MissionStore;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * Where an Agent stands (lot 3 of « Processus par consigne », 14/11): the plan it keeps up to date, step by step,
 * and the log of what it did and why. One record per work, child of it; the folder's Activity tab reads it like a
 * process run, and a woken Agent starts again from it rather than from the whole conversation.
 */
final class MissionPlans
{
    public const KIND = 'mission_plan';
    public const STATES = ['todo', 'doing', 'waiting', 'done', 'skipped'];
    private const LOG = 50;

    public function __construct(private MissionStore $store)
    {
    }

    /** @return array<string,mixed> */
    public static function tool(): array
    {
        return [
            'handler' => 'gesture', 'read_only' => true, 'preauthorized' => true, 'credits' => 0,
            'label' => MissionGestures::LABELS[MissionGestures::PLAN],
            'description' => 'Tient à jour ton plan dans le dossier, que l’équipe lit sans ouvrir la conversation. '
                . 'Appelle-le au début avec toutes les étapes du travail, puis à chaque étape commencée, finie ou en attente, '
                . 'en renvoyant toujours la liste complète, et avec log : ce que tu viens de faire et pourquoi, en une phrase.',
            'parameters' => ['type' => 'object', 'properties' => [
                'steps' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 30, 'items' => [
                    'type' => 'object', 'properties' => [
                        'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
                        'status' => ['type' => 'string', 'enum' => self::STATES, 'description' => 'todo à faire, doing en cours, waiting en attente d’une personne, done fait, skipped écarté.'],
                        'note' => ['type' => 'string', 'maxLength' => 200],
                    ], 'required' => ['label', 'status'], 'additionalProperties' => false,
                ]],
                'log' => ['type' => 'string', 'maxLength' => 300, 'description' => 'Ce que tu viens de faire et pourquoi.'],
            ], 'required' => ['steps'], 'additionalProperties' => false],
        ];
    }

    /** @return array<string,mixed> what the Agent is told */
    public function keep(array $mission, array $arguments, WorkFolderEntity $folder): array
    {
        $record = $this->store->create(self::KIND, $mission['workspace_id'], $mission['owner_id'], 'plan:' . $mission['id'], [
            'mission_id' => (string) $mission['id'], 'folder_id' => (string) $folder->getId(),
            'agent' => (string) ($mission['payload']['configuration']['agent_label'] ?? 'Agent'), 'steps' => [], 'log' => [],
        ], (string) $mission['id'], 'active');
        $record['payload']['steps'] = array_map(static fn (array $step): array => [
            'label' => mb_substr(trim((string) $step['label']), 0, 120),
            'status' => in_array($step['status'] ?? '', self::STATES, true) ? $step['status'] : 'todo',
            'note' => mb_substr(trim((string) ($step['note'] ?? '')), 0, 200),
        ], array_slice((array) $arguments['steps'], 0, 30));
        $line = mb_substr(trim((string) ($arguments['log'] ?? '')), 0, 300);
        if ($line !== '') {
            $record['payload']['log'] = array_slice([...$record['payload']['log'], ['at' => time(), 'text' => $line]], -self::LOG);
        }
        $record['payload']['updated_at'] = time();
        $this->store->save($record);
        $done = count(array_filter($record['payload']['steps'], static fn (array $step): bool => in_array($step['status'], ['done', 'skipped'], true)));

        return ['saved' => true, 'done' => $done, 'steps' => count($record['payload']['steps'])];
    }

    /** The plan as a woken Agent reads it: where it stands, and its last moves. Empty without a plan. */
    public function summary(string $missionId, string $workspaceId): string
    {
        $record = $this->store->byKey(self::KIND, $workspaceId, 'plan:' . $missionId);
        if ($record === null || $record['payload']['steps'] === []) {
            return '';
        }
        $words = ['todo' => 'à faire', 'doing' => 'en cours', 'waiting' => 'en attente', 'done' => 'fait', 'skipped' => 'écarté'];
        $lines = array_map(static fn (array $step): string => '- [' . $words[$step['status']] . '] ' . $step['label']
            . ($step['note'] !== '' ? ' (' . $step['note'] . ')' : ''), $record['payload']['steps']);
        $log = array_map(static fn (array $entry): string => '- ' . $entry['text'], array_slice($record['payload']['log'], -5));

        return "\n\nTon plan, tel que tu l’as laissé :\n" . implode("\n", $lines)
            . ($log !== [] ? "\nTes derniers pas :\n" . implode("\n", $log) : '')
            . "\nMets-le à jour avec folder_plan à mesure que tu avances.";
    }

    /** @return list<array<string,mixed>> the plans of this folder's Agents, the latest first */
    public function ofFolder(WorkFolderEntity $folder): array
    {
        $shown = [];
        // ponytail: the space's last 200 plans, read in PHP; a folder index if they grow.
        foreach ($this->store->list(self::KIND, (string) $folder->getWorkspace()->getId(), null, 200) as $plan) {
            if (($plan['payload']['folder_id'] ?? '') !== (string) $folder->getId()) {
                continue;
            }
            try {
                // What the run spent against its cap (lot 4), in sight of the team.
                $credits = MissionWaits::budget($this->store->get((string) $plan['payload']['mission_id']));
            } catch (\Throwable) {
                $credits = null;
            }
            $shown[] = [
                'id' => $plan['id'], 'mission_id' => $plan['payload']['mission_id'], 'agent' => $plan['payload']['agent'], 'credits' => $credits,
                'steps' => $plan['payload']['steps'], 'log' => array_reverse(array_slice($plan['payload']['log'], -10)),
                'updated_at' => (int) ($plan['payload']['updated_at'] ?? $plan['updated_at']),
            ];
        }
        usort($shown, static fn (array $a, array $b): int => $b['updated_at'] <=> $a['updated_at']);
        // One card per Agent (14/11): each message in the chat starts a new work, and the older plan only went stale.
        $latest = [];
        foreach ($shown as $plan) {
            $latest[$plan['agent']] ??= $plan;
        }
        // Its credits too: what all its works on this folder cost, a plan written or not, not only the last one
        // (14/11: « 121 sur 2000 » for a prospect that had cost about 700). The cap stays the last work's.
        // ponytail: the space's last 200 works, read in PHP, like the plans above.
        $spent = [];
        foreach ($this->store->list('mission', (string) $folder->getWorkspace()->getId(), null, 200) as $mission) {
            $onFolder = array_filter((array) ($mission['payload']['sources'] ?? []), static fn ($source): bool
                => is_array($source) && ($source['type'] ?? '') === 'work_folder' && ($source['id'] ?? '') === (string) $folder->getId());
            if ($onFolder !== []) {
                $agent = (string) ($mission['payload']['configuration']['agent_label'] ?? '');
                $spent[$agent] = ($spent[$agent] ?? 0) + MissionWaits::budget($mission)['used'];
            }
        }
        foreach ($latest as $agent => $plan) {
            if ($plan['credits'] !== null) {
                $latest[$agent]['credits']['total'] = max($spent[$agent] ?? 0, $plan['credits']['used']);
            }
        }

        return array_slice(array_values($latest), 0, 10);
    }
}
