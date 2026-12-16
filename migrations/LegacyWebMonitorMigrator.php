<?php

declare(strict_types=1);

namespace Migrations;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

/**
 * Version44720 (mysql and sqlite) copies the legacy web monitors into the old Veille's tables.
 * Kept next to the migrations once src/Watch was removed (16/11), so a fresh install still runs them.
 */
final class LegacyWebMonitorMigrator
{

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
            $mapped = $this->map($row, $legacyId);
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

    /**
     * @param array<string,mixed> $row
     * @return array{status:string,health:string,name:string,frequency_minutes:int,next_run_at:?string,last_run_at:?string,last_error_code:?string,last_error_message:?string,consecutive_failures:int,created_at:string,updated_at:string,config:array<string,mixed>}
     */
    private function map(array $row, string $legacyId): array
    {
        $legacyStatus = (string) ($row['status'] ?? 'active');
        $failed = $legacyStatus === 'failed';
        $paused = $legacyStatus === 'paused';
        $metadata = $this->metadata($row['metadata'] ?? null);
        $createdAt = $this->date($row['created_at'] ?? null);
        $updatedAt = $this->date($row['updated_at'] ?? $row['created_at'] ?? null);

        return [
            'status' => $paused ? 'paused' : 'active',
            'health' => $failed ? 'error' : 'healthy',
            'name' => $this->name($row),
            'frequency_minutes' => max(15, min((int) ($row['frequency_minutes'] ?? 1440), 43200)),
            'next_run_at' => $paused ? null : $this->date($row['next_check_at'] ?? null),
            'last_run_at' => $this->nullableDate($row['last_checked_at'] ?? null),
            'last_error_code' => $failed ? 'legacy_failed' : null,
            'last_error_message' => $this->errorMessage($failed, $metadata),
            'consecutive_failures' => $failed ? 3 : 0,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
            'config' => [
                'migration' => [
                    'source' => 'web_monitor',
                    'legacy_id' => $legacyId,
                    'legacy_status' => $legacyStatus,
                    'migrated_at' => gmdate('c'),
                ],
                'legacy_metadata' => $metadata,
            ],
        ];
    }

    /** @param array<string,mixed> $row */
    private function name(array $row): string
    {
        $url = trim((string) ($row['url'] ?? ''));
        $title = trim((string) ($row['title'] ?? ''));
        $host = parse_url($url, PHP_URL_HOST);
        $name = $title !== '' ? $title : $this->hostOrUrl($host, $url);

        return mb_substr($name !== '' ? $name : 'Veille web migrée', 0, 160);
    }

    private function hostOrUrl(mixed $host, string $url): string
    {
        return is_string($host) && $host !== '' ? $host : $url;
    }

    /** @param array<string,mixed> $metadata */
    private function errorMessage(bool $failed, array $metadata): ?string
    {
        if (!$failed) {
            return null;
        }

        return mb_substr(
            trim((string) ($metadata['last_error'] ?? 'Échec du moniteur historique.')),
            0,
            1000,
        );
    }

    /** @return array<string,mixed> */
    private function metadata(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function nullableDate(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : $this->date($value);
    }

    private function date(mixed $value): string
    {
        try {
            return (new DateTimeImmutable(is_string($value) && $value !== '' ? $value : 'now'))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return gmdate('Y-m-d H:i:s');
        }
    }
}
