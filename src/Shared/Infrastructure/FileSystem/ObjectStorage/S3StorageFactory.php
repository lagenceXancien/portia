<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem\ObjectStorage;

use League\Flysystem\AwsS3V3\AwsS3V3Adapter;

/**
 * Builds the adapters of the private areas of the bucket (US-071): private
 * uploads and private embeddings. They are never reachable by URL.
 */
final class S3StorageFactory
{
    public function __construct(
        private S3ClientFactory $clients,
    ) {
    }

    public function adapter(ObjectStorageConfiguration $configuration, string $prefix): AwsS3V3Adapter
    {
        $options = $configuration->serverSideEncryption === ''
            ? []
            : ['ServerSideEncryption' => $configuration->serverSideEncryption];

        return new AwsS3V3Adapter(
            $this->clients->internal($configuration),
            $configuration->bucket,
            $prefix,
            options: $options,
        );
    }
}
