<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Storage;

use InvalidArgumentException;

/**
 * Validated, immutable S3 settings for Watch evidence.
 *
 * Keeping parsing and validation out of the storage factory makes it
 * impossible to construct an adapter from partially validated settings.
 */
final readonly class WatchS3EvidenceConfiguration
{
    public string $bucket;
    public string $region;
    public string $prefix;
    public string $endpoint;
    public string $serverSideEncryption;
    public string $kmsKeyId;
    public string $accessKeyId;
    public string $secretAccessKey;
    public string $sessionToken;
    public bool $useIamRole;
    public bool $usePathStyleEndpoint;
    public bool $insecureEndpoint;

    /**
     * @param array<string,mixed> $configuration
     */
    public function __construct(array $configuration)
    {
        $this->insecureEndpoint = (bool) (
            $configuration['allow_insecure_endpoint'] ?? false
        );
        $this->bucket = $this->bucket($configuration);
        $this->region = $this->region($configuration);
        $this->prefix = $this->prefix($configuration);
        $this->endpoint = $this->endpoint($configuration);
        $this->serverSideEncryption = $this->encryption($configuration);
        $this->kmsKeyId = trim((string) ($configuration['kms_key_id'] ?? ''));
        $this->accessKeyId = trim((string) ($configuration['access_key_id'] ?? ''));
        $this->secretAccessKey = trim((string) (
            $configuration['secret_access_key'] ?? ''
        ));
        $this->sessionToken = trim((string) ($configuration['session_token'] ?? ''));
        $this->useIamRole = (bool) ($configuration['use_iam_role'] ?? false);
        $this->usePathStyleEndpoint = (bool) (
            $configuration['use_path_style_endpoint'] ?? false
        );

        $this->assertEncryptionKey();
    }

    /** @param array<string,mixed> $configuration */
    private function bucket(array $configuration): string
    {
        $bucket = trim((string) ($configuration['bucket'] ?? ''));
        if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $bucket)) {
            throw new InvalidArgumentException('WATCH_S3_BUCKET is missing or invalid.');
        }

        return $bucket;
    }

    /** @param array<string,mixed> $configuration */
    private function region(array $configuration): string
    {
        $region = trim((string) ($configuration['region'] ?? ''));
        if (!preg_match('/^[a-z0-9-]{2,32}$/', $region)) {
            throw new InvalidArgumentException('WATCH_S3_REGION is missing or invalid.');
        }

        return $region;
    }

    /** @param array<string,mixed> $configuration */
    private function prefix(array $configuration): string
    {
        $prefix = trim(
            str_replace('\\', '/', (string) ($configuration['prefix'] ?? 'watch-evidence')),
            '/',
        );
        if ($prefix === '' || str_contains($prefix, '..')) {
            throw new InvalidArgumentException('WATCH_S3_PREFIX is invalid.');
        }
        if (!preg_match('#^[a-zA-Z0-9/_\-.]+$#', $prefix)) {
            throw new InvalidArgumentException('WATCH_S3_PREFIX is invalid.');
        }

        return $prefix;
    }

    /** @param array<string,mixed> $configuration */
    private function endpoint(array $configuration): string
    {
        $endpoint = trim((string) ($configuration['endpoint'] ?? ''));
        if ($endpoint === '') {
            return '';
        }

        $parts = $this->originParts($endpoint);
        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme === 'https') {
            return $endpoint;
        }
        if ($scheme === 'http' && $this->insecureEndpoint) {
            return $endpoint;
        }

        throw new InvalidArgumentException('WATCH_S3_ENDPOINT must be an HTTPS origin.');
    }

    /**
     * @return array{scheme:string,host:string}
     */
    private function originParts(string $endpoint): array
    {
        $parts = parse_url($endpoint);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new InvalidArgumentException('WATCH_S3_ENDPOINT must be an HTTPS origin.');
        }
        foreach (['user', 'pass', 'query', 'fragment'] as $forbidden) {
            if (isset($parts[$forbidden])) {
                throw new InvalidArgumentException('WATCH_S3_ENDPOINT must be an HTTPS origin.');
            }
        }
        if (isset($parts['path']) && !in_array($parts['path'], ['', '/'], true)) {
            throw new InvalidArgumentException('WATCH_S3_ENDPOINT must be an HTTPS origin.');
        }

        /** @var array{scheme:string,host:string} $parts */
        return $parts;
    }

    /** @param array<string,mixed> $configuration */
    private function encryption(array $configuration): string
    {
        $encryption = trim((string) (
            $configuration['server_side_encryption'] ?? 'AES256'
        ));
        if (!in_array($encryption, ['AES256', 'aws:kms'], true)) {
            throw new InvalidArgumentException('WATCH_S3_SSE must be AES256 or aws:kms.');
        }

        return $encryption;
    }

    private function assertEncryptionKey(): void
    {
        if ($this->serverSideEncryption === 'aws:kms' && $this->kmsKeyId === '') {
            throw new InvalidArgumentException(
                'WATCH_S3_KMS_KEY_ID is required for aws:kms.',
            );
        }
    }

    public function assertCredentials(): void
    {
        if (($this->accessKeyId === '') !== ($this->secretAccessKey === '')) {
            throw new InvalidArgumentException(
                'WATCH_S3_ACCESS_KEY_ID and WATCH_S3_SECRET_ACCESS_KEY '
                . 'must be configured together.',
            );
        }
        if ($this->accessKeyId === '' && !$this->useIamRole) {
            throw new InvalidArgumentException(
                'S3 credentials or WATCH_S3_USE_IAM_ROLE=true are required.',
            );
        }
    }
}
