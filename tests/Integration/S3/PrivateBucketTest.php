<?php

declare(strict_types=1);

namespace Tests\Integration\S3;

use Aws\History;
use Aws\Middleware;
use Shared\Infrastructure\FileSystem\Adapters\S3CdnAdapter;
use Shared\Infrastructure\FileSystem\Adapters\SignedUrlAdapterInterface;
use Shared\Infrastructure\FileSystem\CdnAdapterCollectionInterface;
use Shared\Infrastructure\FileSystem\ObjectStorage\BucketInspector;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;
use Shared\Infrastructure\FileSystem\PrivateEmbeddingStorageInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;

/**
 * US-072 / US-075: the bucket is private and encrypted; a file is only
 * reachable through a URL signed for a short time.
 */
final class PrivateBucketTest extends ObjectStorageTestCase
{
    private const CONTENTS = 'Rapport été 2026, 日本語, 🚀';

    public function testFileIsWrittenReadAndDeletedThroughTheApplication(): void
    {
        $key = $this->store('rapport.txt', self::CONTENTS);
        $cdn = $this->cdn();

        self::assertSame(S3CdnAdapter::LOOKUP_KEY, $cdn->getAdapterLookupKey());
        self::assertTrue($cdn->fileExists($key));
        self::assertSame(self::CONTENTS, $cdn->read($key));
        self::assertSame(strlen(self::CONTENTS), $cdn->fileSize($key));

        $cdn->delete($key);

        self::assertFalse($cdn->fileExists($key));
    }

    public function testIntegrityIsTheSameInTheStorage(): void
    {
        // Fixed content: the same bytes on every run and on every machine.
        $key = $this->store('integrite.bin', str_repeat(hash('sha256', 'avatawork-integrity', true), 2048));
        $original = $this->cdn()->read($key);

        $head = $this->client()->headObject([
            'Bucket' => $this->configuration()->bucket,
            'Key' => ObjectStorageConfiguration::PREFIX_UPLOADS . '/' . $key,
        ]);

        self::assertSame(32 * 2048, (int) $head['ContentLength']);
        self::assertSame(md5($original), trim((string) $head['ETag'], '"'));
    }

    public function testObjectIsEncryptedAtRest(): void
    {
        $key = $this->store('chiffre.txt', self::CONTENTS);

        $head = $this->client()->headObject([
            'Bucket' => $this->configuration()->bucket,
            'Key' => ObjectStorageConfiguration::PREFIX_UPLOADS . '/' . $key,
        ]);

        self::assertSame($this->configuration()->serverSideEncryption, (string) $head['ServerSideEncryption']);
        self::assertNotSame('', (string) $head['ServerSideEncryption']);
    }

    public function testAnonymousReadIsRefused(): void
    {
        $key = $this->store('prive.txt', self::CONTENTS);
        $url = $this->client()->getObjectUrl(
            $this->configuration()->bucket,
            ObjectStorageConfiguration::PREFIX_UPLOADS . '/' . $key,
        );

        $response = $this->fetch($url);

        self::assertContains($response['status'], [401, 403]);
        self::assertStringNotContainsString('Rapport', $response['body']);
    }

    public function testNoAccessControlListIsEverSentWithAnObject(): void
    {
        $history = new History();
        $client = (new S3ClientFactory())->internal($this->configuration());
        $client->getHandlerList()->appendSign(Middleware::history($history));

        $key = ObjectStorageConfiguration::PREFIX_UPLOADS . '/' . $this->prefix . '/sans-acl.txt';
        $this->forget($this->prefix . '/sans-acl.txt');
        $client->upload($this->configuration()->bucket, $key, 'x', 'public-read');

        self::assertCount(1, $history);
        self::assertFalse($history->getLastRequest()->hasHeader('x-amz-acl'));
        self::assertArrayNotHasKey('ACL', $history->getLastCommand()->toArray());
        self::assertContains(
            $this->fetch($client->getObjectUrl($this->configuration()->bucket, $key))['status'],
            [401, 403],
            'a file written as "public-read" is not public',
        );
    }

    public function testSignedStorageUrlWorksThenExpires(): void
    {
        $key = $this->store('signe.txt', self::CONTENTS);
        $url = $this->adapter()->storageUrl($key, 2, 'inline');

        $valid = $this->fetch($url);
        self::assertSame(200, $valid['status']);
        self::assertSame(self::CONTENTS, $valid['body']);

        sleep(4);

        self::assertSame(403, $this->fetch($url)['status']);
    }

    public function testSignedStorageUrlIsBoundToItsFile(): void
    {
        $key = $this->store('a.txt', 'fichier A');
        $other = $this->store('b.txt', 'fichier B');
        $url = $this->adapter()->storageUrl($key, 60, 'inline');

        $forged = str_replace(rawurlencode('a.txt'), rawurlencode('b.txt'), str_replace('/a.txt', '/b.txt', $url));

        self::assertNotSame($url, $forged);
        self::assertSame(403, $this->fetch($forged)['status']);
        self::assertTrue($this->cdn()->fileExists($other));
    }

    public function testActiveContentIsDownloadedNeverDisplayed(): void
    {
        $key = $this->store('page.html', '<script>alert(1)</script>');

        $response = $this->fetch($this->adapter()->storageUrl($key, 60, 'attachment'));

        self::assertSame(200, $response['status']);
        self::assertStringStartsWith('attachment', $response['headers']['content-disposition'][0] ?? '');
        self::assertSame('application/octet-stream', $response['headers']['content-type'][0] ?? '');
    }

    public function testPrivateAreasLiveInTheBucketToo(): void
    {
        $uploads = $this->service(PrivateStorageInterface::class);
        $embeddings = $this->service(PrivateEmbeddingStorageInterface::class);
        $name = $this->prefix . '.json';

        $uploads->write($name, '{"private":true}');
        $embeddings->write($name, '{"embedding":[0.1,0.2]}');

        try {
            self::assertSame('{"private":true}', $uploads->read($name));
            self::assertSame('{"embedding":[0.1,0.2]}', $embeddings->read($name));
            self::assertFalse($this->cdn()->fileExists($name), 'private areas are not under the uploads prefix');

            $prefixes = [
                ObjectStorageConfiguration::PREFIX_PRIVATE_UPLOADS,
                ObjectStorageConfiguration::PREFIX_PRIVATE_EMBEDDINGS,
            ];
            foreach ($prefixes as $prefix) {
                $url = $this->client()->getObjectUrl($this->configuration()->bucket, $prefix . '/' . $name);
                self::assertContains($this->fetch($url)['status'], [401, 403]);
            }
        } finally {
            $uploads->delete($name);
            $embeddings->delete($name);
        }
    }

    public function testBucketReportHasNoFailure(): void
    {
        $report = (new BucketInspector($this->configuration(), new S3ClientFactory()))->report();
        $statuses = array_column($report, 'status', 'check');

        self::assertSame(BucketInspector::OK, $statuses['anonymous read']);
        self::assertSame(BucketInspector::OK, $statuses['signed read']);
        self::assertSame(BucketInspector::OK, $statuses['encryption at rest']);
        self::assertNotContains(BucketInspector::FAILED, $statuses);
    }

    private function adapter(): SignedUrlAdapterInterface
    {
        $adapter = $this->service(CdnAdapterCollectionInterface::class)->get(S3CdnAdapter::LOOKUP_KEY);
        self::assertInstanceOf(SignedUrlAdapterInterface::class, $adapter);

        return $adapter;
    }
}
