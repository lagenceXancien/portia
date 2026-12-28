<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Application\AgentAudience;
use AgentWork\Application\MissionAccess;
use AgentWork\Application\MissionGestures;
use AgentWork\Application\MissionService;
use AgentWork\Application\MissionTools;
use AgentWork\Application\ProcessSheet;
use AgentWork\Domain\AuthorizationMode;
use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Trying a process on a real folder without anything happening (lot 3, 15/11, « L'essayer avant de l'allumer »).
 * Each step says what it would do, in order; each Agent step really works, in a dry run: the operation gateway
 * notes every change instead of making it, and keeps only the mail it prepares, to show it. No task, notice,
 * folder or mail comes out of it. Every Agent step is tried on the folder as it is today, each one alone.
 */
final class ProcessDryRun
{
    public const KIND = 'process_dry_run';
    private const MAX_STEPS = 40;

    public function __construct(
        private ProcessTemplates $templates,
        private MissionStore $store,
        private MissionService $missions,
        private AgentAudience $audience,
        private MissionAccess $access,
    ) {
    }

    /** @return array<string,mixed> the trial as the screen shows it */
    public function start(WorkspaceEntity $workspace, UserEntity $user, string $processId, WorkFolderEntity $folder): array
    {
        $process = $this->templates->get($processId, (string) $workspace->getId());
        $positions = array_column($this->audience->settings($workspace)['positions'] ?? [], 'name', 'id');
        $trial = 'dry:' . bin2hex(random_bytes(8));
        $lines = [];
        foreach (self::path((array) $process['payload']['nodes'], (array) $process['payload']['edges']) as $index => $node) {
            $line = ['type' => (string) $node['type'], 'label' => (string) (($node['label'] ?? '') ?: ProcessSheet::kind((string) $node['type']))];
            if ($node['type'] === 'agent') {
                $mission = $this->missions->create($workspace, $user, [
                    'agent_id' => $node['config']['agent_id'], 'prompt' => $node['config']['prompt'],
                    'sources' => [['type' => 'work_folder', 'id' => (string) $folder->getId()]],
                    'notify_email' => false, 'authorization_mode' => AuthorizationMode::UNATTENDED_DEFAULT, 'dry_run' => true,
                ], $trial . ':' . $index, 'process');
                $line += ['who' => (string) ($mission['payload']['configuration']['agent_label'] ?? ''), 'mission_id' => (string) $mission['id']];
            } else {
                $line += ['who' => $this->who($node['config']['who'] ?? null, $positions), 'detail' => self::detail($node)];
            }
            $lines[] = $line;
        }
        $record = $this->store->create(self::KIND, (string) $workspace->getId(), (string) $user->getId(), $trial, [
            'process_id' => $processId, 'name' => (string) $process['payload']['name'],
            'folder_id' => (string) $folder->getId(), 'folder' => $folder->getName(), 'lines' => $lines,
        ], null, 'active');

        return $this->view($record);
    }

    /** @return array<string,mixed> */
    public function read(string $id, WorkspaceEntity $workspace, UserEntity $user): array
    {
        $record = $this->store->get($id, (string) $workspace->getId());
        if ($record['kind'] !== self::KIND || $record['owner_id'] !== (string) $user->getId()) {
            throw new \InvalidArgumentException('dry_run_not_found');
        }

        return $this->view($record);
    }

    /**
     * The steps in the order a run takes them: from the start, the « yes » or first way at each fork.
     *
     * @return list<array<string,mixed>>
     */
    public static function path(array $nodes, array $edges): array
    {
        $byId = array_column($nodes, null, 'id');
        $path = [];
        $at = 'start';
        $seen = [];
        while (count($path) < self::MAX_STEPS && !isset($seen[$at])) {
            $seen[$at] = true;
            $ways = array_values(array_filter($edges, static fn (array $edge): bool => ($edge['from'] ?? '') === $at));
            usort($ways, static fn (array $a, array $b): int => (int) !in_array($a['port'] ?? '', ['next', 'yes'], true) <=> (int) !in_array($b['port'] ?? '', ['next', 'yes'], true));
            $at = (string) ($ways[0]['to'] ?? '');
            $node = $byId[$at] ?? null;
            if ($node === null || $node['type'] === 'end') {
                break;
            }
            $path[] = $node;
        }

        return $path;
    }

    /** @return array<string,mixed> */
    private function view(array $record): array
    {
        $workspace = (string) $record['workspace_id'];
        $lines = [];
        $running = false;
        foreach ($record['payload']['lines'] as $line) {
            if (isset($line['mission_id'])) {
                $mission = $this->store->get($line['mission_id'], $workspace);
                $done = in_array($mission['status'], ['succeeded', 'failed', 'cancelled'], true);
                $running = $running || !$done;
                $would = [];
                $deposit = null;
                foreach ($this->store->all('operation', $workspace, $line['mission_id']) as $operation) {
                    if (($operation['payload']['simulated'] ?? false) === true) {
                        $context = (array) ($operation['payload']['context'] ?? []);
                        $name = (string) ($operation['payload']['name'] ?? '');
                        $would[] = (string) ($context['what'] ?? MissionTools::label($name) ?? $name);
                        // What it would have handed in, to read it as if it were there.
                        if ($name === MissionTools::DELIVERABLE) {
                            $given = $operation['payload']['arguments'] ?? [];
                            $text = (string) ($given['content'] ?? '')
                                ?: implode("\n\n", array_column($given['edits'] ?? [], 'new_string'));
                            $deposit = mb_substr($text, 0, 6000) ?: $deposit;
                        }
                    }
                }
                $mail = $this->store->list(MissionGestures::MAIL, $workspace, $line['mission_id'], 1)[0]['payload'] ?? null;
                $line = ['status' => $done ? ($mission['status'] === 'succeeded' ? 'done' : 'failed') : 'running', 'would' => array_values(array_unique(array_filter($would))), 'mail' => $mail, 'deposit' => $deposit] + $line;
                unset($line['mission_id']);
            }
            $lines[] = $line;
        }

        return [
            'id' => (string) $record['id'],
            'name' => $record['payload']['name'],
            'folder' => $record['payload']['folder'],
            'folder_id' => $record['payload']['folder_id'],
            'running' => $running,
            'lines' => $lines,
        ];
    }

    private function who(mixed $who, array $positions): string
    {
        return match ($who['type'] ?? null) {
            'launcher' => __('Whoever launches it'),
            'position' => (string) ($positions[$who['id'] ?? ''] ?? ''),
            'user' => (string) ($this->access->nameOf((string) ($who['id'] ?? '')) ?? ''),
            default => '',
        };
    }

    /** What the step waits for, when it does. */
    private static function detail(array $node): string
    {
        $config = (array) ($node['config'] ?? []);

        return match ($node['type']) {
            'wait' => isset($config['days']) ? __(':days days', [':days' => (int) $config['days']]) : '',
            'client' => __('Waits for the client up to :days days', [':days' => (int) ($config['due_days'] ?? 0)]),
            // Not run in a trial (08/12): it would really act in the application.
            'action' => __(':app · :action, not run in a trial', [
                ':app' => (string) ($config['tool']['app'] ?? ''), ':action' => (string) ($config['tool']['action'] ?? ''),
            ]),
            'task', 'approval' => (int) ($config['due_days'] ?? 0) > 0 ? __('Within :days days', [':days' => (int) $config['due_days']]) : '',
            default => '',
        };
    }
}
