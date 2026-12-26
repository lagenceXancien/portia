<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionState;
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
            'description' => 'Montre les étapes de ton travail et où tu en es : la personne les voit cochées au fil du '
                . 'travail, et l’équipe les lit dans le dossier s’il y en a un. Dès que le travail a au moins trois '
                . 'étapes ou plusieurs documents à remettre ; jamais pour une demande simple. Donne toutes les étapes '
                . 'au début, puis renvoie la liste complète quand une étape commence, finit ou attend, dans le même '
                . 'envoi que ton action suivante plutôt que seul. log : ce que tu viens de faire et pourquoi, en une '
                . 'phrase.',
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
    public function keep(array $mission, array $arguments, ?WorkFolderEntity $folder): array
    {
        $record = $this->store->create(self::KIND, $mission['workspace_id'], $mission['owner_id'], 'plan:' . $mission['id'], [
            'mission_id' => (string) $mission['id'], 'folder_id' => (string) $folder?->getId(),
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

    /** The plan of one work, or null without one. @return array<string,mixed>|null */
    public function of(string $missionId, string $workspaceId): ?array
    {
        return $this->store->byKey(self::KIND, $workspaceId, 'plan:' . $missionId)['payload'] ?? null;
    }

    /** The plan as the Chat says it to someone who follows: a mark, then the step. */
    public static function lines(array $plan): string
    {
        $marks = ['done' => '✓', 'skipped' => '✓', 'doing' => '▸', 'waiting' => '⏸', 'todo' => '○'];

        return implode("\n", array_map(static fn (array $step): string => ($marks[$step['status']] ?? '○') . ' ' . $step['label']
            . ($step['note'] !== '' ? ' — ' . $step['note'] : ''), $plan['steps']));
    }

    /**
     * The Agents at work on this folder (Yves, 22/11): one line each in « À faire », seen by whoever reads the folder;
     * its plan stays in the Chat. Not those a process started: its own line already says where it stands.
     *
     * @return list<array{mission_id:string,agent:string,owner_id:string,done:int,total:int,waiting:bool}>
     */
    public function working(WorkFolderEntity $folder): array
    {
        $lines = [];
        $workspaceId = (string) $folder->getWorkspace()->getId();
        // ponytail: the space's last 200 works, newest first, read in PHP; a folder index if they grow.
        foreach ($this->store->list('mission', $workspaceId, null, 200) as $mission) {
            $agent = (string) ($mission['payload']['configuration']['agent_label'] ?? 'Agent');
            // At work or waiting for someone; not one stuck on its provider's error (« reconciliation », seen 22/11).
            $state = MissionState::tryFrom((string) $mission['status']);
            if (isset($lines[$agent]) || ($mission['payload']['created_by_trigger'] ?? '') === 'process'
                || $state === null || $state->terminal() || $state === MissionState::RECONCILIATION
                || self::folderOf($mission) !== (string) $folder->getId()) {
                continue;
            }
            // Its plan, when it wrote one: an Agent may work without (seen on the recette, 22/11).
            $steps = $this->of((string) $mission['id'], $workspaceId)['steps'] ?? [];
            $lines[$agent] = [
                'mission_id' => (string) $mission['id'], 'agent' => $agent, 'owner_id' => (string) $mission['owner_id'],
                'done' => count(array_filter($steps, static fn (array $step): bool => in_array($step['status'], ['done', 'skipped'], true))),
                'total' => count($steps),
                'waiting' => in_array($state, [
                    MissionState::WAITING_USER,
                    MissionState::WAITING_APPROVAL,
                    MissionState::WAITING_BUDGET,
                    MissionState::PAUSED,
                ], true),
            ];
        }

        return array_values($lines);
    }

    /** The project a work is on: the first folder among its sources, or ''. */
    public static function folderOf(array $mission): string
    {
        foreach ((array) ($mission['payload']['sources'] ?? []) as $source) {
            if (is_array($source) && ($source['type'] ?? '') === 'work_folder') {
                return (string) ($source['id'] ?? '');
            }
        }

        return '';
    }
}
