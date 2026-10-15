<?php

declare(strict_types=1);

namespace Watch\Application\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final readonly class LegacyWebMonitorDatabaseMigrator
{
    public function __construct(private LegacyWebMonitorMigrationMapper $mapper = new LegacyWebMonitorMigrationMapper())
    {
    }

    public function migrate(Connection $connection): int
    {
        $migrated = 0;
        $fallbackFolders = [];
        $rows = $connection->fetchAllAssociative(
            'SELECT legacy.* FROM web_monitor legacy'
            . ' LEFT JOIN watch native ON native.legacy_web_monitor_id = legacy.id'
            . ' WHERE native.id IS NULL'
        );

        foreach ($rows as $row) {
            $legacyBinary = $this->binary($row['id']);
            $workspaceBinary = $this->binary($row['workspace_id']);
            $userBinary = $this->binary($row['user_id']);
            $folderBinary = $row['folder_id'] === null
                ? $this->fallbackFolder($connection, $workspaceBinary, $userBinary, $fallbackFolders)
                : $this->binary($row['folder_id']);
            $legacyId = Uuid::fromBytes($legacyBinary)->toString();
            $mapped = $this->mapper->map($row, $legacyId);
            $watchBinary = Uuid::uuid7()->getBytes();
            $sourceBinary = Uuid::uuid7()->getBytes();
            $nextDigest = $mapped['status'] === 'active' ? gmdate('Y-m-d 08:00:00', strtotime('+1 day')) : null;
            $url = trim((string) $row['url']);

            $connection->executeStatement(
                'INSERT INTO watch (id, workspace_id, folder_id, owner_user_id, legacy_web_monitor_id, name,'
                . ' mode, topic, frequency_minutes, status, health, min_confidence, min_novelty, notify_urgent,'
                . ' digest_enabled, digest_time, timezone, next_run_at, last_run_at, next_digest_at,'
                . ' last_error_code, last_error_message, consecutive_failures, config, lock_version,'
                . ' created_at, updated_at, archived_at)'
                . ' VALUES (:id, :workspace, :folder, :owner, :legacy, :name, :mode, NULL, :frequency,'
                . ' :status, :health, 0.85, 0.70, 1, 1, :digest_time, :timezone, :next_run, :last_run,'
                . ' :next_digest, :error_code, :error_message, :failures, :config, 1, :created, :updated, NULL)',
                [
                    'id' => $watchBinary, 'workspace' => $workspaceBinary, 'folder' => $folderBinary,
                    'owner' => $userBinary, 'legacy' => $legacyBinary, 'name' => $mapped['name'], 'mode' => 'url',
                    'frequency' => $mapped['frequency_minutes'], 'status' => $mapped['status'],
                    'health' => $mapped['health'],
                    'digest_time' => '08:00', 'timezone' => 'UTC', 'next_run' => $mapped['next_run_at'],
                    'last_run' => $mapped['last_run_at'], 'next_digest' => $nextDigest,
                    'error_code' => $mapped['last_error_code'], 'error_message' => $mapped['last_error_message'],
                    'failures' => $mapped['consecutive_failures'],
                    'config' => json_encode($mapped['config'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'created' => $mapped['created_at'], 'updated' => $mapped['updated_at'],
                ],
                [
                    'id' => ParameterType::BINARY, 'workspace' => ParameterType::BINARY,
                    'folder' => ParameterType::BINARY, 'owner' => ParameterType::BINARY,
                    'legacy' => ParameterType::BINARY,
                ],
            );

            $connection->executeStatement(
                'INSERT INTO watch_source (id, watch_id, kind, value, canonical_key, reliability, is_primary,'
                . ' state, last_hash, last_fetched_at, etag, last_modified, metadata, created_at, updated_at)'
                . ' VALUES (:id, :watch, :kind, :value, :canonical, 0.8, 0, :state, :last_hash, :last_fetched,'
                . ' NULL, NULL, :metadata, :created, :updated)',
                [
                    'id' => $sourceBinary, 'watch' => $watchBinary, 'kind' => 'url', 'value' => $url,
                    'canonical' => hash('sha256', $url), 'state' => $mapped['health'] === 'error' ? 'error' : 'active',
                    'last_hash' => $row['last_hash'] ?? null, 'last_fetched' => $mapped['last_run_at'],
                    'metadata' => json_encode(['migrated_from' => $legacyId], JSON_THROW_ON_ERROR),
                    'created' => $mapped['created_at'], 'updated' => $mapped['updated_at'],
                ],
                ['id' => ParameterType::BINARY, 'watch' => ParameterType::BINARY],
            );
            ++$migrated;
        }

        return $migrated;
    }

    /** @param array<string,string> $cache */
    private function fallbackFolder(Connection $connection, string $workspace, string $user, array &$cache): string
    {
        $key = bin2hex($workspace) . ':' . bin2hex($user);
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        $existing = $connection->fetchOne(
            'SELECT id FROM work_folder'
            . ' WHERE workspace_id = :workspace AND owner_user_id = :owner AND name = :name'
            . ' ORDER BY created_at ASC',
            ['workspace' => $workspace, 'owner' => $user, 'name' => 'Veille migrée'],
            ['workspace' => ParameterType::BINARY, 'owner' => ParameterType::BINARY],
        );
        if ($existing !== false) {
            return $cache[$key] = $this->binary($existing);
        }
        $folderId = Uuid::uuid7()->getBytes();
        $connection->executeStatement(
            'INSERT INTO work_folder (id, workspace_id, owner_user_id, parent_id, type, name, summary,'
            . ' client_website, client_industry, client_primary_need, status, created_at, updated_at)'
            . ' VALUES (:id, :workspace, :owner, NULL, :type, :name, :summary, NULL, NULL, NULL,'
            . ' :status, :created, NULL)',
            [
                'id' => $folderId, 'workspace' => $workspace, 'owner' => $user, 'type' => 'project',
                'name' => 'Veille migrée',
                'summary' => 'Dossier créé automatiquement pour reprendre les moniteurs web sans dossier.',
                'status' => 'active', 'created' => gmdate('Y-m-d H:i:s'),
            ],
            [
                'id' => ParameterType::BINARY,
                'workspace' => ParameterType::BINARY,
                'owner' => ParameterType::BINARY,
            ],
        );
        return $cache[$key] = $folderId;
    }

    private function binary(mixed $value): string
    {
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }
        if (!is_string($value) || strlen($value) !== 16) {
            throw new RuntimeException('Legacy web monitor contains an invalid binary UUID.');
        }
        return $value;
    }
}
