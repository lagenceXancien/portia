<?php

declare(strict_types=1);

namespace Watch\Application\Migration;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class LegacyWebMonitorMigrationMapper
{
    /**
     * @param array<string,mixed> $row
     * @return array{status:string,health:string,name:string,frequency_minutes:int,next_run_at:?string,last_run_at:?string,last_error_code:?string,last_error_message:?string,consecutive_failures:int,created_at:string,updated_at:string,config:array<string,mixed>}
     */
    public function map(array $row, string $legacyId): array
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
