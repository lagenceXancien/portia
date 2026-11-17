<?php

declare(strict_types=1);

namespace Presentation\Services;

use AgentWork\Infrastructure\Persistence\MissionStore;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;

/**
 * Where a folder stands (07/11): one record per folder, set by a process, by hand from the board,
 * or by an Agent (14/11). Out of ProcessRuns so an Agent's tools reach it without the process engine.
 */
final class FolderStages
{
    public const KIND = 'folder_stage';

    public function __construct(private MissionStore $store)
    {
    }

    /** @return array{stage: string, process: string, by: string, at: int}|null */
    public function set(WorkFolderEntity $folder, UserEntity $person, string $stage, string $process = ''): ?array
    {
        $payload = [
            'stage' => mb_substr(trim($stage), 0, 60), 'process' => $process,
            'by' => trim($person->getFirstName()->value . ' ' . $person->getLastName()->value), 'at' => time(),
        ];
        $this->place((string) $folder->getWorkspace()->getId(), (string) $person->getId(), (string) $folder->getId(), $payload);

        return $this->of($folder);
    }

    /** The one record that says where a folder stands, created or rewritten. */
    public function place(string $workspaceId, string $ownerId, string $folderId, array $payload): void
    {
        $key = 'folder-stage:' . $folderId;
        // 17/11: whoever sets it, the stage is one of the workspace's statuses (a name it did not know joins it).
        $payload['stage'] = (new FolderStatuses($this->store))->canonical($workspaceId, (string) $payload['stage']);
        $mark = $payload['stage'] === '' ? [] : [['stage' => $payload['stage'], 'at' => $payload['at']]];
        $first = $payload + ['history' => $mark];
        $record = $this->store->create(self::KIND, $workspaceId, $ownerId, $key, $first, $folderId, 'active');
        $kept = $record['payload'];
        if ($kept === $first) {
            return;
        }
        // The date of each stage reached (11/11), in order; a folder placed before that starts from where it stood.
        $before = ($kept['stage'] ?? '') === '' ? [] : [['stage' => $kept['stage'], 'at' => (int) ($kept['at'] ?? 0)]];
        $history = array_values((array) ($kept['history'] ?? $before));
        $last = $history === [] ? null : $history[array_key_last($history)]['stage'];
        if ($mark !== [] && $last !== $payload['stage']) {
            $history[] = $mark[0];
        }
        $record['payload'] = $payload
            + (isset($kept['answers']) ? ['answers' => $kept['answers']] : [])
            + ['history' => array_slice($history, -40)];
        $this->store->save($record);
    }

    /** @return array{stage: string, process: string, at: int}|null where the folder stands, if anyone said */
    public function of(WorkFolderEntity $folder): ?array
    {
        $workspaceId = (string) $folder->getWorkspace()->getId();
        $record = $this->store->byKey(self::KIND, $workspaceId, 'folder-stage:' . $folder->getId());

        return ($record['payload']['stage'] ?? '') === '' ? null : $record['payload'];
    }
}
