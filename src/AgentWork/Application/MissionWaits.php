<?php

declare(strict_types=1);

namespace AgentWork\Application;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderTaskStatus;

/**
 * An Agent waits (lot 2 of « Processus par consigne », 14/11): for the tasks and approvals it gave in its folder
 * to be closed, or for a date. It ends its turn and costs nothing meanwhile; one record per wait, child of the work,
 * due at its date or at once when its last task closes. `WakeWaitingAgents` resumes the work then, in its own session.
 */
final class MissionWaits
{
    public const KIND = 'mission_wait';
    /** Longer than this, the provider's session may be gone: the work restarts from what it filed. */
    public const MAX_DAYS = 30;
    /** The credits a run may spend, wake-ups included, when its Agent sets none (lot 4: measured 66 for five steps). */
    public const RUN_BUDGET = 2000.0;

    /** @return array{used: float, cap: float} what a run has spent against its cap */
    public static function budget(array $mission): array
    {
        $payload = $mission['payload'];

        return [
            'used' => (float) ($payload['charged_credits'] ?? $payload['charged_base'] ?? 0),
            'cap' => (float) ($payload['configuration']['run_budget'] ?? self::RUN_BUDGET),
        ];
    }

    public function __construct(private MissionStore $store, private WorkFolderTaskRepositoryInterface $tasks)
    {
    }

    /**
     * Waits in a work someone launched, or in a process step (lot 5: the process holds the step until the Agent
     * ends); a routine is not resumed this way.
     */
    public static function canWait(array $mission): bool
    {
        return in_array($mission['payload']['created_by_trigger'] ?? 'manual', ['manual', 'chat', 'process'], true);
    }

    /** @return array<string,mixed> */
    public static function tool(): array
    {
        return [
            'handler' => 'gesture', 'read_only' => true, 'preauthorized' => true, 'credits' => 0,
            'label' => MissionGestures::LABELS[MissionGestures::WAIT],
            'description' => 'Attend que les tâches ou validations que tu as données dans ce travail soient closes, ou une date, sans rien coûter. '
                . 'Après l’appel, termine ton tour tout de suite, sans conclure le travail : Portia le reprendra ici même, dans cette conversation, '
                . 'en te disant ce qui s’est passé (validé, refusé et pourquoi, fait, ou délai passé). Donne task_ids, days, ou les deux (le premier arrivé).',
            'parameters' => ['type' => 'object', 'properties' => [
                'task_ids' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'minLength' => 36, 'maxLength' => 36],
                    'description' => 'Les task_id rendus par folder_give_task ou folder_request_approval : réveil quand toutes sont closes.'],
                'days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_DAYS, 'description' => 'Réveil au plus tard dans ce nombre de jours.'],
                'note' => ['type' => 'string', 'maxLength' => 300, 'description' => 'Ce que tu attends, en une ligne, affiché dans le dossier.'],
            ], 'additionalProperties' => false],
        ];
    }

    /** @return array<string,mixed> what the Agent is told */
    public function wait(array $mission, array $arguments, WorkFolderEntity $folder): array
    {
        if (!self::canWait($mission)) {
            throw new MissionException('wait_not_available', 422, 'Ce travail ne peut pas être repris seul : termine-le maintenant.');
        }
        $ids = array_values(array_unique(array_map('strval', (array) ($arguments['task_ids'] ?? []))));
        $days = (int) ($arguments['days'] ?? 0);
        if ($ids === [] && $days === 0) {
            throw new MissionException('wait_needs_something', 422, 'Donne task_ids, days, ou les deux.');
        }
        $titles = [];
        foreach ($ids as $id) {
            $task = $this->task($id);
            if ($task === null || ($task->getMetadata()['agent_mission'] ?? null) !== (string) $mission['id']) {
                throw new MissionException('wait_unknown_task', 422, 'La tâche ' . $id . ' n’a pas été donnée par ce travail : n’attends que les task_id que tu as reçus.');
            }
            $titles[] = $task->getTitle();
        }
        $until = time() + ($days > 0 ? $days : self::MAX_DAYS) * 86400;
        // One wait at a time: a new one replaces the last, and those an earlier work of the same Agent left on
        // this folder (14/11: each chat message is a new work; the relance waited for a brief already received).
        $agent = (string) ($mission['payload']['configuration']['agent_label'] ?? 'Agent');
        $older = array_filter($this->store->list(self::KIND, $mission['workspace_id'], null, 200), static fn (array $wait): bool
            => in_array($wait['status'], ['active', 'blocked'], true)
                && (($wait['parent_id'] ?? '') === (string) $mission['id']
                    || (($wait['payload']['folder_id'] ?? '') === (string) $folder->getId() && ($wait['payload']['agent'] ?? '') === $agent)));
        foreach ($older as $old) {
            $old['status'] = 'done';
            $old['payload']['reason'] = 'replaced';
            $this->store->save($old);
        }
        $record = $this->store->create(self::KIND, $mission['workspace_id'], $mission['owner_id'],
            'wait:' . $mission['id'] . ':' . MissionStore::fingerprint([$ids, $days, $arguments['note'] ?? '', microtime(true)]), [
                'mission_id' => (string) $mission['id'], 'folder_id' => (string) $folder->getId(),
                'agent' => (string) ($mission['payload']['configuration']['agent_label'] ?? 'Agent'),
                'task_ids' => $ids, 'until_at' => $until, 'dated' => $days > 0,
                'note' => mb_substr(trim((string) ($arguments['note'] ?? '')), 0, 300),
            ], (string) $mission['id'], 'blocked');
        // Made blocked, then dated: never due, even for an instant, before its date.
        $record['status'] = 'active';
        $record['next_at'] = $until;
        $this->store->save($record);
        // Already closed while it was deciding to wait: due at once.
        if ($ids !== [] && $this->allClosed($ids)) {
            $this->due($record, 'tasks');
        }

        return [
            'waiting_for' => $titles, 'until' => date('Y-m-d', $until),
            'next' => 'Attente notée. Termine ton tour maintenant, en une phrase qui dit ce que tu attends : Portia reprendra ce travail ici même.',
        ];
    }

    /** A task given by an Agent was closed: the wait on it falls due once all its tasks are. */
    public function taskChanged(WorkFolderTaskEntity $task): void
    {
        $mission = $task->getMetadata()['agent_mission'] ?? null;
        if (!is_string($mission) || !self::closed($task)) {
            return;
        }
        $workspace = (string) $task->getFolder()->getWorkspace()->getId();
        foreach ($this->store->underWay(self::KIND, $workspace, [$mission]) as $wait) {
            $ids = $wait['payload']['task_ids'] ?? [];
            if (in_array((string) $task->getId(), $ids, true) && $this->allClosed($ids)) {
                $this->due($wait, 'tasks');
            }
        }
    }

    /**
     * What happened while the Agent waited, as it is told when it resumes.
     */
    public function report(array $wait): string
    {
        $lines = [];
        foreach ($wait['payload']['task_ids'] ?? [] as $id) {
            $task = $this->task((string) $id);
            if ($task === null) {
                $lines[] = '- La tâche ' . $id . ' a été supprimée.';
                continue;
            }
            $metadata = $task->getMetadata() ?? [];
            $approval = ($metadata['process_kind'] ?? '') === 'approval';
            $state = match ($task->getStatus()) {
                WorkFolderTaskStatus::DONE => $approval ? 'validée' : 'faite',
                WorkFolderTaskStatus::CANCELLED => $approval ? 'refusée' : 'annulée',
                default => 'toujours ouverte',
            };
            $by = trim((string) ($metadata['process_by'] ?? ''));
            $reason = trim((string) ($metadata['process_reason'] ?? ''));
            // A refusal says why; a task done says what the person answered (a name, a decision…).
            $said = $reason === '' ? '' : ($approval ? ' — raison : ' : ' — réponse : ') . $reason;
            $lines[] = '- « ' . $task->getTitle() . ' » : ' . $state . ($by !== '' ? ' par ' . $by : '') . $said . '.';
        }
        if (($wait['payload']['reason'] ?? '') !== 'tasks') {
            $lines[] = '- Le délai que tu avais fixé est passé.';
        }

        return "Ton attente est terminée. Ce qui s’est passé :\n" . implode("\n", $lines);
    }

    /** @return list<array<string,mixed>> what the Agents of this folder wait for, for its Activity tab */
    public function ofFolder(WorkFolderEntity $folder): array
    {
        $shown = [];
        // ponytail: the space's last 200 waits, read in PHP; a folder index if they grow.
        foreach ($this->store->list(self::KIND, (string) $folder->getWorkspace()->getId(), null, 200) as $wait) {
            if ($wait['status'] !== 'active' || ($wait['payload']['folder_id'] ?? '') !== (string) $folder->getId()) {
                continue;
            }
            $tasks = [];
            foreach ($wait['payload']['task_ids'] ?? [] as $id) {
                $task = $this->task((string) $id);
                if ($task !== null) {
                    $tasks[] = ['id' => (string) $task->getId(), 'title' => $task->getTitle(), 'closed' => self::closed($task)];
                }
            }
            $shown[] = [
                'id' => $wait['id'], 'mission_id' => $wait['payload']['mission_id'], 'agent' => $wait['payload']['agent'],
                'note' => $wait['payload']['note'], 'tasks' => $tasks,
                'until_at' => !empty($wait['payload']['dated']) ? (int) $wait['payload']['until_at'] : null,
            ];
        }

        return $shown;
    }

    private function due(array $wait, string $reason): void
    {
        $wait['next_at'] = 0;
        $wait['payload']['reason'] = $reason;
        $this->store->save($wait);
    }

    /** @param list<string> $ids */
    private function allClosed(array $ids): bool
    {
        foreach ($ids as $id) {
            $task = $this->task($id);
            if ($task !== null && !self::closed($task)) {
                return false;
            }
        }

        return true;
    }

    private static function closed(WorkFolderTaskEntity $task): bool
    {
        return in_array($task->getStatus(), [WorkFolderTaskStatus::DONE, WorkFolderTaskStatus::CANCELLED], true);
    }

    private function task(string $id): ?WorkFolderTaskEntity
    {
        try {
            return $this->tasks->ofId(new Id($id));
        } catch (\Throwable) {
            return null;
        }
    }
}
