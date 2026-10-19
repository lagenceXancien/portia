<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Storage;

use Aws\CommandInterface;
use Aws\Credentials\Credentials;
use Aws\S3\S3Client;
use Aws\S3\S3ClientInterface;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\AwsS3V3\PortableVisibilityConverter;
use League\Flysystem\Filesystem;
use League\Flysystem\Visibility;
use Watch\Domain\Services\EvidenceStorageInterface;

final class WatchS3EvidenceStorageFactory
{
    public function __construct(private ?S3ClientInterface $client = null)
    {
    }

    public function create(
        WatchS3EvidenceConfiguration $settings,
    ): EvidenceStorageInterface {
        $client = $this->client ?? $this->client($settings);
        $options = [
            'ServerSideEncryption' => $settings->serverSideEncryption,
            // BucketOwnerEnforced rejects ACL headers. The bucket policy is
            // therefore the privacy boundary for this adapter.
            'before_upload' => static function (CommandInterface $command): void {
                unset($command['ACL']);
            },
        ];
        if ($settings->kmsKeyId !== '') {
            $options['SSEKMSKeyId'] = $settings->kmsKeyId;
        }

        $adapter = new AwsS3V3Adapter(
            $client,
            $settings->bucket,
            $settings->prefix,
            new PortableVisibilityConverter(Visibility::PRIVATE),
            options: $options,
        );

        return new FlysystemEvidenceStorage(
            new Filesystem($adapter),
            '',
            EvidenceVisibilityMode::BUCKET_POLICY,
        );
    }

    private function client(
        WatchS3EvidenceConfiguration $settings,
    ): S3ClientInterface {
        $settings->assertCredentials();
        $options = [
            'version' => 'latest',
            'region' => $settings->region,
            'retries' => 3,
            'http' => [
                'connect_timeout' => 5,
                'timeout' => 20,
            ],
        ];
        if ($settings->endpoint !== '') {
            $options['endpoint'] = $settings->endpoint;
            $options['use_path_style_endpoint'] = $settings->usePathStyleEndpoint;
        }
        if ($settings->accessKeyId !== '') {
            $options['credentials'] = new Credentials(
                $settings->accessKeyId,
                $settings->secretAccessKey,
                $settings->sessionToken !== '' ? $settings->sessionToken : null,
            );
        }

        return new S3Client($options);
    }
}
