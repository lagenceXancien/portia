<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem\Adapters;

use Aws\S3\S3ClientInterface;
use Easy\Container\Attributes\Inject;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use Override;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;

/**
 * User files in a private S3-compatible bucket (US-071, US-072).
 *
 * The URL of a file stays the application URL, /uploads/<key>, exactly as
 * with the local adapter: every URL already stored keeps working. The
 * application checks the access, then redirects to the storage URL signed
 * for a short time.
 */
class S3CdnAdapter extends AwsS3V3Adapter implements CdnAdapterInterface, SignedUrlAdapterInterface
{
    public const LOOKUP_KEY = 's3';

    private string $base;
    private S3ClientInterface $browserClient;
    private ObjectStorageConfiguration $configuration;

    /** @param array<string, mixed> $storage */
    public function __construct(
        S3ClientFactory $clients,
        #[Inject('config.storage')]
        array $storage,
        #[Inject('option.site.is_secure')]
        mixed $isSecure = null,
        #[Inject('option.site.domain')]
        string $domain = '',
    ) {
        $this->configuration = new ObjectStorageConfiguration($storage);
        $this->browserClient = $clients->browser($this->configuration);
        $this->base = ((bool) $isSecure ? 'https://' : 'http://') . trim($domain, '/');

        parent::__construct(
            $clients->internal($this->configuration),
            $this->configuration->bucket,
            ObjectStorageConfiguration::PREFIX_UPLOADS,
            options: $this->writeOptions($this->configuration),
        );
    }

    #[Override]
    public function isEnabled(): bool
    {
        return $this->configuration->usesObjectStorage();
    }

    #[Override]
    public function getName(): string
    {
        return 'S3';
    }

    #[Override]
    public function getUrl(string $path): string
    {
        return $this->base
            . '/uploads/'
            . preg_replace('/(\/+)/', '/', trim($path, '/'));
    }

    #[Override]
    public function storageUrl(string $path, int $ttl, string $disposition): string
    {
        $parameters = [
            'Bucket' => $this->configuration->bucket,
            'Key' => ObjectStorageConfiguration::PREFIX_UPLOADS . '/' . ltrim($path, '/'),
        ];
        if ($disposition === 'attachment') {
            $parameters['ResponseContentDisposition'] = 'attachment';
            $parameters['ResponseContentType'] = 'application/octet-stream';
        }

        $request = $this->browserClient->createPresignedRequest(
            $this->browserClient->getCommand('GetObject', $parameters),
            '+' . max(1, $ttl) . ' seconds',
        );

        return (string) $request->getUri();
    }

    /** @return array<string, string> */
    private function writeOptions(ObjectStorageConfiguration $configuration): array
    {
        if ($configuration->serverSideEncryption === '') {
            return [];
        }

        return ['ServerSideEncryption' => $configuration->serverSideEncryption];
    }
}
