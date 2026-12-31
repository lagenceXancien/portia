<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Luma\Client;
use Ai\Infrastructure\Services\Luma\ImageService;
use Ai\Infrastructure\Services\Luma\LumaTemporaryInputSweeper;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use League\Flysystem\Visibility;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Luma Photon 1 and Photon Flash 1 take up to four reference images
 * ("You can use up to 4 images as references.", docs.lumalabs.ai, image
 * generation), sent as `image_ref` entries: each one a temporary public CDN
 * input, all deleted once the call is over, success or failure.
 */
final class LumaPhotonReferencesTest extends TestCase
{
    private const MODELS = ['luma/photon-1', 'luma/photon-flash-1'];

    /** @var list<string> */
    private array $written = [];
    /** @var list<string> */
    private array $deleted = [];
    /** @var list<array> */
    private array $writeOptions = [];
    /** @var array<string, string> */
    private array $writtenContents = [];

    public function testTheRegistryLimitIsTheProvidersLimit(): void
    {
        foreach (self::MODELS as $key) {
            $card = $this->registryCard($key);
            self::assertSame(ImageService::MAX_REFERENCES, $card['config']['images']['limit'], $key);
        }
        self::assertSame(4, ImageService::MAX_REFERENCES);
    }

    public function testPhotonIsOfferedInCreateAndInEdit(): void
    {
        // Create sends the references as `image_ref`; Edit stays offered (Sana, 02/12): it modifies the
        // source image, which is the Edit adapter's job, not this one's.
        foreach (self::MODELS as $key) {
            $product = $this->registryCard($key)['config']['product'];
            self::assertSame(['image.create', 'image.edit'], $product['workflows'], $key);
            self::assertContains('text-to-image', $product['features'], $key);
            self::assertContains('image-edit', $product['features'], $key);
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function referenceCounts(): array
    {
        return ['one' => [1], 'two' => [2], 'the limit' => [4]];
    }

    /**
     * @dataProvider referenceCounts
     */
    public function testEveryReferenceIsSentAsAPublicImageRef(int $count): void
    {
        $sent = null;
        $api = $this->createMock(Client::class);
        $api->expects(self::once())->method('sendRequest')
            ->with('POST', '/dream-machine/v1/generations/image', self::callback(
                static function (array $body) use (&$sent): bool {
                    $sent = $body;

                    return true;
                },
            ))
            ->willReturn($this->lumaResponse());

        $entity = $this->service($api, $this->billing(self::once(), self::once()))->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('luma/photon-1'),
            ['prompt' => 'a cat', 'images' => $this->uploads($count)],
        );

        self::assertCount($count, $sent['image_ref']);
        self::assertArrayNotHasKey('modify_image_ref', $sent);
        self::assertCount($count, $this->written);
        foreach ($sent['image_ref'] as $i => $ref) {
            self::assertSame(['url', 'weight'], array_keys($ref));
            self::assertSame('https://cdn.avatawork.test/' . $this->written[$i], $ref['url']);
            self::assertSame(0.85, $ref['weight']);
        }
        self::assertCount($count, array_unique(array_column($sent['image_ref'], 'url')));
        foreach ($this->written as $key) {
            self::assertStringStartsWith(LumaTemporaryInputSweeper::PREFIX, $key);
        }
        // The temporary URLs are deleted: they are not kept with the creation.
        self::assertFalse(isset($entity->getRequestParams()->image_ref));
        self::assertSame('a cat', $entity->getRequestParams()->prompt);
    }

    public function testEveryTemporaryInputIsWrittenPublicAndDeletedOnSuccess(): void
    {
        $api = $this->createMock(Client::class);
        $api->method('sendRequest')->willReturn($this->lumaResponse());

        $this->service($api, $this->billing(self::once(), self::once()))->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('luma/photon-flash-1'),
            ['prompt' => 'a cat', 'images' => $this->uploads(3)],
        );

        self::assertCount(3, $this->written);
        self::assertSame($this->written, $this->deleted);
        self::assertCount(3, $this->writeOptions);
        foreach ($this->writeOptions as $options) {
            self::assertSame(Visibility::PUBLIC, $options['visibility'] ?? null);
        }
    }

    public function testEveryTemporaryInputIsDeletedWhenLumaFails(): void
    {
        $api = $this->createMock(Client::class);
        $api->method('sendRequest')->willThrowException(new RuntimeException('luma down'));

        try {
            $this->service($api, $this->billing(self::once(), self::once()))->generateImage(
                $this->createMock(WorkspaceEntity::class),
                $this->createMock(UserEntity::class),
                new Model('luma/photon-1'),
                ['prompt' => 'a cat', 'images' => $this->uploads(4)],
            );
            self::fail('The provider failure must reach the caller.');
        } catch (RuntimeException $e) {
            self::assertSame('luma down', $e->getMessage());
        }

        self::assertCount(4, $this->written);
        self::assertSame($this->written, $this->deleted);
    }

    public function testInputsAlreadyWrittenAreDeletedWhenALaterReferenceIsInvalid(): void
    {
        $api = $this->createMock(Client::class);
        $api->expects(self::never())->method('sendRequest');
        $uploads = $this->uploads(2);
        $uploads[] = new UploadedFile(
            (new StreamFactory())->createStream('not an image'),
            12,
            UPLOAD_ERR_OK,
            'bad.png',
            'image/png',
        );

        $refused = false;
        try {
            $this->service($api, $this->billing(self::once(), self::once()))->generateImage(
                $this->createMock(WorkspaceEntity::class),
                $this->createMock(UserEntity::class),
                new Model('luma/photon-1'),
                ['prompt' => 'a cat', 'images' => $uploads],
            );
        } catch (Throwable) {
            $refused = true;
        }

        self::assertTrue($refused, 'An invalid reference must be refused.');
        self::assertCount(2, $this->written);
        self::assertSame($this->written, $this->deleted);
    }

    public function testAFailedDeletionDoesNotStopTheOthers(): void
    {
        $api = $this->createMock(Client::class);
        $api->method('sendRequest')->willReturn($this->lumaResponse());

        $this->service($api, $this->billing(self::once(), self::once()), failDeleteOf: 0)->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('luma/photon-1'),
            ['prompt' => 'a cat', 'images' => $this->uploads(3)],
        );

        self::assertCount(3, $this->written);
        self::assertSame(array_slice($this->written, 1), $this->deleted);
    }

    public function testOneMoreThanTheLimitIsRefusedBeforeAnyReservation(): void
    {
        $api = $this->createMock(Client::class);
        $api->expects(self::never())->method('sendRequest');
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->expects(self::never())->method('estimate');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');

        try {
            $this->service($api, $this->billing(self::never(), self::never()), $calculator, $em)->generateImage(
                $this->createMock(WorkspaceEntity::class),
                $this->createMock(UserEntity::class),
                new Model('luma/photon-1'),
                ['prompt' => 'a cat', 'images' => $this->uploads(ImageService::MAX_REFERENCES + 1)],
            );
            self::fail('Five references must be refused.');
        } catch (DomainException $e) {
            self::assertStringContainsString('4', $e->getMessage());
        }

        self::assertSame([], $this->written, 'nothing is uploaded for a refused request');
    }

    public function testReferencesDoNotChangeTheReservation(): void
    {
        // Luma publishes one price per image; nothing in its docs bills references,
        // and the Photon cards carry no `reference_pricing`.
        $reserved = [];
        foreach ([0, 1, 4] as $count) {
            $api = $this->createMock(Client::class);
            $api->method('sendRequest')->willReturn($this->lumaResponse());
            $billing = $this->createMock(BillingService::class);
            $billing->expects(self::once())->method('reserve')->willReturnCallback(
                static function ($workspace, CreditCount $estimate) use (&$reserved, $count): void {
                    $reserved[$count] = $estimate->value;
                },
            );
            $this->service($api, $billing, $this->realCalculator())->generateImage(
                $this->createMock(WorkspaceEntity::class),
                $this->createMock(UserEntity::class),
                new Model('luma/photon-1'),
                ['prompt' => 'a cat'] + ($count > 0 ? ['images' => $this->uploads($count)] : []),
            );
        }

        self::assertCount(3, $reserved);
        self::assertGreaterThan(0, $reserved[0]);
        self::assertEquals($reserved[0], $reserved[1]);
        self::assertEquals($reserved[0], $reserved[4]);
    }

    public function testWithoutReferencesNoImageRefIsSent(): void
    {
        $sent = null;
        $api = $this->createMock(Client::class);
        $api->method('sendRequest')->willReturnCallback(function (string $m, string $p, array $body) use (&$sent) {
            $sent = $body;

            return $this->lumaResponse();
        });

        $this->service($api, $this->billing(self::once(), self::once()))->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('luma/photon-1'),
            ['prompt' => 'a cat'],
        );

        self::assertArrayNotHasKey('image_ref', $sent);
        self::assertArrayNotHasKey('modify_image_ref', $sent);
        self::assertSame([], $this->written);
    }

    public function testEveryInputIsStillOnTheCdnWhenLumaFetchesIt(): void
    {
        $deletedAtCall = null;
        $writtenAtCall = null;
        $api = $this->createMock(Client::class);
        $api->expects(self::once())->method('sendRequest')->willReturnCallback(
            function () use (&$deletedAtCall, &$writtenAtCall): Response {
                $deletedAtCall = $this->deleted;
                $writtenAtCall = $this->written;

                return $this->lumaResponse();
            },
        );

        $this->service($api, $this->billing(self::once(), self::once()))->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('luma/photon-1'),
            ['prompt' => 'a cat', 'images' => $this->uploads(3)],
        );

        // Luma reads the URLs during the call: none may be gone yet.
        self::assertSame([], $deletedAtCall);
        self::assertCount(3, $writtenAtCall);
        self::assertSame($this->written, $this->deleted);
    }

    public function testEachReferenceIsWrittenWithItsOwnBytesAndType(): void
    {
        $sent = null;
        $api = $this->createMock(Client::class);
        $api->method('sendRequest')->willReturnCallback(
            function (string $m, string $p, array $body) use (&$sent): Response {
                $sent = $body;

                return $this->lumaResponse();
            },
        );
        $sources = [
            ['red.png', 'image/png', self::gdImage('png', [255, 0, 0])],
            ['green.jpg', 'image/jpeg', self::gdImage('jpeg', [0, 255, 0])],
            ['blue.png', 'image/png', self::gdImage('png', [0, 0, 255])],
            ['grey.gif', 'image/gif', self::gdImage('gif', [128, 128, 128])],
        ];
        $uploads = [];
        foreach ($sources as [$name, $mime, $bytes]) {
            $uploads[] = new UploadedFile(
                (new StreamFactory())->createStream($bytes),
                strlen($bytes),
                UPLOAD_ERR_OK,
                $name,
                $mime,
            );
        }

        $this->service($api, $this->billing(self::once(), self::once()))->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('luma/photon-1'),
            ['prompt' => 'a cat', 'images' => $uploads],
        );

        self::assertCount(4, $this->written);
        foreach (['png', 'jpg', 'png', 'gif'] as $i => $extension) {
            $key = $this->written[$i];
            self::assertStringEndsWith('.' . $extension, $key);
            self::assertSame($sources[$i][2], $this->writtenContents[$key], 'reference ' . $i);
            self::assertSame('https://cdn.avatawork.test/' . $key, $sent['image_ref'][$i]['url']);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function photonCards(): array
    {
        return [
            'photon-1' => ['luma/photon-1', 'photon-1'],
            'photon-flash-1' => ['luma/photon-flash-1', 'photon-flash-1'],
        ];
    }

    /**
     * @dataProvider photonCards
     */
    public function testTheReferenceRequestKeepsTheCardModelAndItsOptions(string $key, string $lumaModel): void
    {
        $sent = null;
        $api = $this->createMock(Client::class);
        $api->method('sendRequest')->willReturnCallback(
            function (string $m, string $p, array $body) use (&$sent): Response {
                $sent = $body;

                return $this->lumaResponse();
            },
        );

        $this->service($api, $this->billing(self::once(), self::once()))->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model($key),
            ['prompt' => 'a cat', 'aspect_ratio' => '1:1', 'images' => $this->uploads(2)],
        );

        self::assertSame('image', $sent['generation_type']);
        self::assertSame('a cat', $sent['prompt']);
        self::assertTrue($sent['sync']);
        self::assertSame('1:1', $sent['aspect_ratio']);
        self::assertSame($lumaModel, $sent['model']);
        self::assertTrue(array_is_list($sent['image_ref']));
        self::assertCount(2, $sent['image_ref']);
    }

    public function testImagesThatAreNotAListAreRefusedBeforeAnyReservation(): void
    {
        $api = $this->createMock(Client::class);
        $api->expects(self::never())->method('sendRequest');

        try {
            $this->service($api, $this->billing(self::never(), self::never()))->generateImage(
                $this->createMock(WorkspaceEntity::class),
                $this->createMock(UserEntity::class),
                new Model('luma/photon-1'),
                ['prompt' => 'a cat', 'images' => $this->uploads(1)[0]],
            );
            self::fail('A single upload outside a list must be refused.');
        } catch (DomainException $e) {
            self::assertSame('Invalid Luma image uploads.', $e->getMessage());
        }

        self::assertSame([], $this->written);
    }

    /**
     * @param array{int, int, int} $rgb
     */
    private static function gdImage(string $format, array $rgb): string
    {
        $img = imagecreatetruecolor(2, 2);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, ...$rgb));
        ob_start();
        match ($format) {
            'png' => imagepng($img),
            'jpeg' => imagejpeg($img),
            'gif' => imagegif($img),
        };
        imagedestroy($img);

        return (string) ob_get_clean();
    }

    private function service(
        Client $api,
        BillingService $billing,
        ?CostCalculator $calculator = null,
        ?EntityManagerInterface $em = null,
        ?int $failDeleteOf = null,
    ): ImageService {
        $this->written = [];
        $this->deleted = [];
        $this->writeOptions = [];
        $this->writtenContents = [];
        $calculator ??= $this->createMock(CostCalculator::class);
        if ($calculator instanceof MockObject) {
            $calculator->method('calculate')->willReturn(new CreditCount(1));
            $calculator->method('estimate')->willReturn(new CreditCount(1));
        }

        $cdn = $this->createMock(CdnInterface::class);
        $n = 0;
        $cdn->method('generatePath')->willReturnCallback(
            static function (string $ext) use (&$n): string {
                return 'images/ref-' . (++$n) . '.' . $ext;
            },
        );
        $cdn->method('write')->willReturnCallback(
            function (string $key, $contents, array $options = []): void {
                if (str_starts_with($key, LumaTemporaryInputSweeper::PREFIX)) {
                    $this->written[] = $key;
                    $this->writeOptions[] = $options;
                    $this->writtenContents[$key] = (string) $contents;
                }
            },
        );
        $cdn->method('getTemporaryUrl')->willReturnCallback(
            static fn (string $key): string => 'https://cdn.avatawork.test/' . $key,
        );
        $cdn->method('getAdapterLookupKey')->willReturn('test');
        $cdn->method('delete')->willReturnCallback(
            function (string $key) use ($failDeleteOf): void {
                if ($failDeleteOf !== null && ($this->written[$failDeleteOf] ?? null) === $key) {
                    throw new RuntimeException('cdn down');
                }
                $this->deleted[] = $key;
            },
        );

        $em ??= $this->createMock(EntityManagerInterface::class);

        return new ImageService(
            $api,
            $this->mediaFetcher(),
            $calculator,
            $cdn,
            $billing,
            $em,
            true,
            true,
        );
    }

    private function billing(mixed $reserve, mixed $release): BillingService
    {
        $billing = $this->createMock(BillingService::class);
        $billing->expects($reserve)->method('reserve');
        $billing->expects($release)->method('release');

        return $billing;
    }

    private function realCalculator(): CostCalculator
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn($this->registry()['directory']);

        return new CostCalculator($registry, ['luma/photon-1' => 5000]);
    }

    private function registry(): array
    {
        return json_decode(
            (string) file_get_contents(__DIR__ . '/../../../config/registry/base.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
    }

    private function registryCard(string $key): array
    {
        foreach ($this->registry()['directory'] as $service) {
            foreach ($service['models'] ?? [] as $model) {
                if ($model['key'] === $key) {
                    return $model;
                }
            }
        }
        self::fail($key . ' is not in the registry');
    }

    private function mediaFetcher(): ProviderMediaFetcher
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse(self::pngBytes(), [
            'response_headers' => ['content-type: image/png'],
        ]));
        $resolver = new class implements DnsResolverInterface {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        };

        return new ProviderMediaFetcher(
            new PublicHttpFetcher($http, new WebResearchUrlGuard($resolver)),
            true,
        );
    }

    /** @return list<UploadedFile> */
    private function uploads(int $count): array
    {
        $files = [];
        for ($i = 0; $i < $count; $i++) {
            $files[] = new UploadedFile(
                (new StreamFactory())->createStream(self::pngBytes()),
                strlen(self::pngBytes()),
                UPLOAD_ERR_OK,
                'reference-' . $i . '.png',
                'image/png',
            );
        }

        return $files;
    }

    private function lumaResponse(): Response
    {
        $response = (new Response())->withHeader('Content-Type', 'application/json');
        $response->getBody()->write(json_encode([
            'assets' => ['image' => 'https://storage.cdn-luma.com/dream_machine/output.png'],
        ], JSON_THROW_ON_ERROR));
        $response->getBody()->rewind();

        return $response;
    }

    private static function pngBytes(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );
    }
}
