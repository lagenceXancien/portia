<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Storage;

use Aws\S3\S3ClientInterface;
use InvalidArgumentException;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Watch\Domain\Services\EvidenceStorageInterface;

final class WatchEvidenceStorageFactory
{
    public function __construct(
        private PrivateStorageInterface $localStorage,
        private ?S3ClientInterface $s3Client = null,
    ) {
    }

    /**
     * @param array<string, mixed>|null $configuration
     */
    public function create(?array $configuration = null): EvidenceStorageInterface
    {
        $configuration ??= $this->environmentConfiguration();
        $driver = strtolower(trim((string) ($configuration['driver'] ?? 'local')));

        return match ($driver) {
            'local' => new FlysystemEvidenceStorage($this->localStorage),
            's3' => $this->createS3Storage($configuration),
            default => throw new InvalidArgumentException('WATCH_EVIDENCE_STORAGE must be local or s3.'),
        };
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function createS3Storage(array $configuration): EvidenceStorageInterface
    {
        $settings = new WatchS3EvidenceConfiguration($configuration);

        return (new WatchS3EvidenceStorageFactory($this->s3Client))
            ->create($settings);
    }

    /** @return array<string, mixed> */
    private function environmentConfiguration(): array
    {
        return [
            'driver' => env('WATCH_EVIDENCE_STORAGE', 'local'),
            'bucket' => env('WATCH_S3_BUCKET', ''),
            'region' => env('WATCH_S3_REGION', ''),
            'prefix' => env('WATCH_S3_PREFIX', 'watch-evidence'),
            'endpoint' => env('WATCH_S3_ENDPOINT', ''),
            'use_path_style_endpoint' => $this->booleanEnvironment('WATCH_S3_USE_PATH_STYLE_ENDPOINT'),
            'allow_insecure_endpoint' => $this->booleanEnvironment('WATCH_S3_ALLOW_INSECURE_ENDPOINT'),
            'access_key_id' => env('WATCH_S3_ACCESS_KEY_ID', ''),
            'secret_access_key' => env('WATCH_S3_SECRET_ACCESS_KEY', ''),
            'session_token' => env('WATCH_S3_SESSION_TOKEN', ''),
            'use_iam_role' => $this->booleanEnvironment('WATCH_S3_USE_IAM_ROLE'),
            'server_side_encryption' => env('WATCH_S3_SSE', 'AES256'),
            'kms_key_id' => env('WATCH_S3_KMS_KEY_ID', ''),
        ];
    }

    private function booleanEnvironment(string $name): bool
    {
        return filter_var((string) env($name, 'false'), FILTER_VALIDATE_BOOL);
    }
}
