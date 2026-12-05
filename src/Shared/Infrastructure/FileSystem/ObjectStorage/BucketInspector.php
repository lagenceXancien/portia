<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem\ObjectStorage;

use Aws\Exception\AwsException;
use Aws\S3\S3ClientInterface;
use GuzzleHttp\Client;
use League\Flysystem\Config;
use Throwable;

/**
 * Checks that the bucket behaves as the application expects (US-072,
 * US-073): reachable, closed to anonymous readers, encrypted at rest, and
 * what its versioning and lifecycle settings are.
 */
final class BucketInspector
{
    public const OK = 'ok';
    public const WARNING = 'warning';
    public const FAILED = 'failed';

    private S3ClientInterface $client;
    private S3ClientInterface $browserClient;

    public function __construct(
        private ObjectStorageConfiguration $configuration,
        private S3ClientFactory $clients,
    ) {
        $this->client = $clients->internal($configuration);
        $this->browserClient = $clients->browser($configuration);
    }

    public function createBucket(): bool
    {
        if ($this->client->doesBucketExistV2($this->configuration->bucket, false)) {
            return false;
        }

        $this->client->createBucket(['Bucket' => $this->configuration->bucket]);

        return true;
    }

    /** @return list<array{check: string, status: string, detail: string}> */
    public function report(): array
    {
        if (!$this->client->doesBucketExistV2($this->configuration->bucket, false)) {
            return [$this->line('bucket', self::FAILED, 'the bucket does not exist or cannot be reached')];
        }

        $path = '.storage-check/' . bin2hex(random_bytes(8)) . '.txt';
        $key = ObjectStorageConfiguration::PREFIX_UPLOADS . '/' . $path;

        try {
            (new S3StorageFactory($this->clients))
                ->adapter($this->configuration, ObjectStorageConfiguration::PREFIX_UPLOADS)
                ->write($path, 'storage check', new Config());

            return [
                $this->line('bucket', self::OK, $this->configuration->bucket),
                $this->anonymousRead($key),
                $this->signedRead($key),
                $this->encryption($key),
                $this->versioning(),
                $this->lifecycle(),
            ];
        } catch (Throwable $exception) {
            return [$this->line('write', self::FAILED, $this->reason($exception))];
        } finally {
            $this->remove($key);
        }
    }

    /** @return array{check: string, status: string, detail: string} */
    private function anonymousRead(string $key): array
    {
        $status = $this->httpStatus($this->client->getObjectUrl($this->configuration->bucket, $key));
        $closed = in_array($status, [401, 403], true);

        return $this->line(
            'anonymous read',
            $closed ? self::OK : self::FAILED,
            $closed ? 'refused (HTTP ' . $status . ')' : 'HTTP ' . $status . ': the bucket is not private',
        );
    }

    /** @return array{check: string, status: string, detail: string} */
    private function signedRead(string $key): array
    {
        $request = $this->client->createPresignedRequest(
            $this->client->getCommand('GetObject', ['Bucket' => $this->configuration->bucket, 'Key' => $key]),
            '+60 seconds',
        );
        $status = $this->httpStatus((string) $request->getUri());
        $host = (string) parse_url($this->browserClient->getEndpoint()->__toString(), PHP_URL_HOST);

        return $this->line(
            'signed read',
            $status === 200 ? self::OK : self::FAILED,
            'HTTP ' . $status . ', browsers are sent to ' . $host,
        );
    }

    /** @return array{check: string, status: string, detail: string} */
    private function encryption(string $key): array
    {
        $head = $this->client->headObject(['Bucket' => $this->configuration->bucket, 'Key' => $key]);
        $algorithm = (string) ($head['ServerSideEncryption'] ?? '');

        return $this->line(
            'encryption at rest',
            self::encryptionStatus($algorithm, $this->configuration->serverSideEncryption),
            $algorithm !== '' ? $algorithm : 'not reported by the storage: confirm with the provider',
        );
    }

    /**
     * The storage must confirm the encryption the application asked for
     * (C2-06): a missing confirmation fails the check instead of warning.
     * Without a requested algorithm (outside production) it is a warning.
     */
    public static function encryptionStatus(string $reported, string $requested): string
    {
        if ($reported !== '') {
            return self::OK;
        }

        return $requested !== '' ? self::FAILED : self::WARNING;
    }

    /** @return array{check: string, status: string, detail: string} */
    private function versioning(): array
    {
        try {
            $result = $this->client->getBucketVersioning(['Bucket' => $this->configuration->bucket]);
        } catch (AwsException $exception) {
            return $this->line('versioning', self::WARNING, 'unknown: ' . $this->reason($exception));
        }

        return $this->line('versioning', self::OK, (string) ($result['Status'] ?? 'Disabled'));
    }

    /** @return array{check: string, status: string, detail: string} */
    private function lifecycle(): array
    {
        try {
            $result = $this->client->getBucketLifecycleConfiguration(['Bucket' => $this->configuration->bucket]);
        } catch (AwsException $exception) {
            return $this->line('lifecycle rules', self::OK, 'none (' . $this->reason($exception) . ')');
        }

        $rules = is_array($result['Rules'] ?? null) ? $result['Rules'] : [];

        return $this->line('lifecycle rules', self::OK, count($rules) . ' rule(s)');
    }

    private function httpStatus(string $url): int
    {
        $response = (new Client())->request('GET', $url, [
            'http_errors' => false,
            'timeout' => 10,
            'allow_redirects' => false,
        ]);

        return $response->getStatusCode();
    }

    private function remove(string $key): void
    {
        try {
            $this->client->deleteObject(['Bucket' => $this->configuration->bucket, 'Key' => $key]);
        } catch (Throwable) {
            // The probe object is a few bytes; a failed removal changes nothing.
        }
    }

    private function reason(Throwable $exception): string
    {
        if ($exception instanceof AwsException && $exception->getAwsErrorCode() !== null) {
            return (string) $exception->getAwsErrorCode();
        }

        return substr($exception->getMessage(), 0, 160);
    }

    /** @return array{check: string, status: string, detail: string} */
    private function line(string $check, string $status, string $detail): array
    {
        return ['check' => $check, 'status' => $status, 'detail' => $detail];
    }
}
