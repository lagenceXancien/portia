<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Ai\Infrastructure\Services\xAi\Client;
use Ai\Infrastructure\Services\xAi\ImageService;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class XAiImageEgressTest extends TestCase
{
    public function testGeneratedImageUsesCredentialFreeMediaBoundary(): void
    {
        $model = new Model('xai/grok-imagine-image');
        $workspace = $this->createMock(WorkspaceEntity::class);
        $user = $this->createMock(UserEntity::class);
        $api = $this->createMock(Client::class);
        $api
            ->expects(self::once())
            ->method('sendRequest')
            ->with('POST', '/v1/images/generations', self::isType('array'))
            ->willReturn($this->jsonResponse([
                'data' => [[
                    'url' => 'https://imgen.x.ai/generated/output.png',
                ]],
            ]));
        $seenOptions = null;
        $http = new MockHttpClient(static function (
            string $method,
            string $url,
            array $options,
        ) use (&$seenOptions): MockResponse {
            $seenOptions = $options;
            return new MockResponse(self::pngBytes(), [
                'response_headers' => ['content-type: image/png'],
            ]);
        });
        $mediaFetcher = $this->mediaFetcher($http);
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('estimate')->willReturn(new CreditCount(1));
        $calculator->method('calculate')->willReturn(new CreditCount(1));
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::once())->method('reserve');
        $billing->expects(self::once())->method('release');
        $cdn = $this->createMock(CdnInterface::class);
        $cdn
            ->expects(self::once())
            ->method('generatePath')
            ->with('png', $workspace, $user)
            ->willReturn('images/output.png');
        $cdn
            ->expects(self::once())
            ->method('write')
            ->with('images/output.png', self::pngBytes());
        $cdn->method('getAdapterLookupKey')->willReturn('test');
        $cdn->method('getUrl')->willReturn(
            'https://cdn.avatawork.test/images/output.png',
        );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');
        $service = $this->service(
            $api,
            $mediaFetcher,
            $calculator,
            $cdn,
            $billing,
            $em,
            $model,
        );

        $image = $service->generateImage(
            $workspace,
            $user,
            $model,
            ['prompt' => 'A safe prompt'],
        );

        self::assertSame(State::UNREAD, $image->getState());
        self::assertSame(
            '93.184.216.34',
            $seenOptions['resolve']['imgen.x.ai'] ?? null,
        );
        foreach (array_keys($seenOptions['headers'] ?? []) as $header) {
            self::assertNotSame('authorization', strtolower((string) $header));
        }
    }

    public function testReferenceImageIsValidatedInlineAndNotPersisted(): void
    {
        $model = new Model('xai/grok-imagine-image');
        $workspace = $this->createMock(WorkspaceEntity::class);
        $user = $this->createMock(UserEntity::class);
        $sentData = null;
        $api = $this->createMock(Client::class);
        $api
            ->expects(self::once())
            ->method('sendRequest')
            ->with(
                'POST',
                '/v1/images/edits',
                self::callback(static function (array $data) use (&$sentData): bool {
                    $sentData = $data;
                    $url = $data['image']['url'] ?? null;

                    return is_string($url)
                        && str_starts_with($url, 'data:image/png;base64,')
                        && ($data['image']['type'] ?? null) === 'image_url';
                }),
            )
            ->willReturn($this->jsonResponse([
                'data' => [[
                    'url' => 'https://imgen.x.ai/generated/edited.png',
                ]],
            ]));
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            self::pngBytes(),
            ['response_headers' => ['content-type: image/png']],
        ));
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('estimate')->willReturn(new CreditCount(1));
        $calculator->method('calculate')->willReturn(new CreditCount(1));
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::once())->method('reserve');
        $billing->expects(self::once())->method('release');
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturn('images/edited.png');
        $cdn->expects(self::once())->method('write');
        $cdn->method('getAdapterLookupKey')->willReturn('test');
        $cdn->method('getUrl')->willReturn(
            'https://cdn.avatawork.test/images/edited.png',
        );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');
        $service = $this->service(
            $api,
            $this->mediaFetcher($http),
            $calculator,
            $cdn,
            $billing,
            $em,
            $model,
        );

        $entity = $service->generateImage(
            $workspace,
            $user,
            $model,
            [
                'prompt' => 'Edit this safely',
                'images' => [$this->uploadedPng()],
            ],
        );

        self::assertIsArray($sentData);
        self::assertFalse(isset($entity->getRequestParams()->images));
        self::assertSame(
            'Edit this safely',
            $entity->getRequestParams()->prompt,
        );
    }

    public function testOversizedReferenceIsRejectedBeforeCreditReservation(): void
    {
        $model = new Model('xai/grok-imagine-image');
        $api = $this->createMock(Client::class);
        $api->expects(self::never())->method('sendRequest');
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->expects(self::never())->method('estimate');
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::never())->method('reserve');
        $billing->expects(self::never())->method('release');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');
        $oversized = new UploadedFile(
            (new StreamFactory())->createStream(self::pngBytes()),
            26 * 1024 * 1024,
            UPLOAD_ERR_OK,
            'reference.png',
            'image/png',
        );

        $this->expectException(ApiException::class);
        $this->service(
            $api,
            $this->inertMediaFetcher(),
            $calculator,
            $this->createMock(CdnInterface::class),
            $billing,
            $em,
            $model,
        )->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            $model,
            ['prompt' => 'prompt', 'images' => [$oversized]],
        );
    }

    public function testMoreThanFiveReferencesAreRejectedBeforeReservation(): void
    {
        $model = new Model('xai/grok-imagine-image');
        $api = $this->createMock(Client::class);
        $api->expects(self::never())->method('sendRequest');
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->expects(self::never())->method('estimate');
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::never())->method('reserve');
        $billing->expects(self::never())->method('release');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');

        $this->expectException(DomainException::class);
        $this->service(
            $api,
            $this->inertMediaFetcher(),
            $calculator,
            $this->createMock(CdnInterface::class),
            $billing,
            $em,
            $model,
        )->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            $model,
            [
                'prompt' => 'prompt',
                'images' => array_map(
                    fn (): UploadedFile => $this->uploadedPng(),
                    range(1, 6),
                ),
            ],
        );
    }

    public function testFiveReferencesAreAllSentToTheProvider(): void
    {
        $model = new Model('xai/grok-imagine-image-2.0');
        $sentData = null;
        $api = $this->createMock(Client::class);
        $api
            ->expects(self::once())
            ->method('sendRequest')
            ->with(
                'POST',
                '/v1/images/edits',
                self::callback(static function (array $data) use (&$sentData): bool {
                    $sentData = $data;

                    return true;
                }),
            )
            ->willReturn($this->jsonResponse([
                'data' => [[
                    'url' => 'https://imgen.x.ai/generated/edited.png',
                ]],
            ]));
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            self::pngBytes(),
            ['response_headers' => ['content-type: image/png']],
        ));
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('estimate')->willReturn(new CreditCount(1));
        $calculator->method('calculate')->willReturn(new CreditCount(1));
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::once())->method('reserve');
        $billing->expects(self::once())->method('release');
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturn('images/edited.png');
        $cdn->method('getAdapterLookupKey')->willReturn('test');
        $cdn->method('getUrl')->willReturn(
            'https://cdn.avatawork.test/images/edited.png',
        );
        $em = $this->createMock(EntityManagerInterface::class);

        $this->service(
            $api,
            $this->mediaFetcher($http),
            $calculator,
            $cdn,
            $billing,
            $em,
            $model,
        )->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            $model,
            [
                'prompt' => 'Combine these',
                'images' => array_map(
                    fn (): UploadedFile => $this->uploadedPng(),
                    range(1, 5),
                ),
            ],
        );

        self::assertIsArray($sentData);
        self::assertArrayNotHasKey('image', $sentData);
        self::assertCount(5, $sentData['images']);
        foreach ($sentData['images'] as $input) {
            self::assertSame('image_url', $input['type']);
            self::assertStringStartsWith('data:image/png;base64,', $input['url']);
        }
    }

    public function testReferencesReachTheProviderInTheOrderGiven(): void
    {
        $pictures = [self::pixel(1), self::pixel(2), self::pixel(3)];

        $sent = $this->edit(new Model('xai/grok-imagine-image-2.0'), $pictures);

        self::assertSame(
            array_map(
                static fn (string $png): string => 'data:image/png;base64,' . base64_encode($png),
                $pictures,
            ),
            array_column($sent['images'], 'url'),
        );
    }

    /** @return array<string,array{string,int}> every xAI image card that takes references, with its limit */
    public static function registryLimits(): array
    {
        $registry = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $cards = [];
        foreach ($registry['directory'] as $provider) {
            if (($provider['key'] ?? null) !== 'xai') {
                continue;
            }
            foreach ($provider['models'] as $card) {
                $limit = $card['config']['images']['limit'] ?? null;
                if ($card['type'] === 'image' && is_int($limit)) {
                    $cards[$card['key']] = [$card['key'], $limit];
                }
            }
        }

        return $cards;
    }

    public function testTheRegistryOffersXaiImageCardsWithReferences(): void
    {
        self::assertArrayHasKey('grok-imagine-image', self::registryLimits());
        self::assertArrayHasKey('grok-imagine-image-2.0', self::registryLimits());
    }

    /**
     * The picker lets the user add as many images as the card says: the
     * adapter must take that many, or the generation fails after the upload.
     *
     * @dataProvider registryLimits
     */
    public function testAsManyReferencesAsTheCardOffersAreAccepted(string $key, int $limit): void
    {
        $sent = $this->edit(
            new Model('xai/' . $key),
            array_map(static fn (int $i): string => self::pixel($i), range(1, $limit)),
        );

        self::assertCount($limit, $limit === 1 ? [$sent['image']] : $sent['images']);
    }

    /**
     * @param list<string> $pictures PNG bytes, one per reference
     * @return array<string,mixed> the body sent to xAI
     */
    private function edit(Model $model, array $pictures): array
    {
        $sentData = null;
        $api = $this->createMock(Client::class);
        $api
            ->expects(self::once())
            ->method('sendRequest')
            ->with(
                'POST',
                '/v1/images/edits',
                self::callback(static function (array $data) use (&$sentData): bool {
                    $sentData = $data;

                    return true;
                }),
            )
            ->willReturn($this->jsonResponse([
                'data' => [['url' => 'https://imgen.x.ai/generated/edited.png']],
            ]));
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            self::pngBytes(),
            ['response_headers' => ['content-type: image/png']],
        ));
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('estimate')->willReturn(new CreditCount(1));
        $calculator->method('calculate')->willReturn(new CreditCount(1));
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturn('images/edited.png');
        $cdn->method('getAdapterLookupKey')->willReturn('test');
        $cdn->method('getUrl')->willReturn('https://cdn.avatawork.test/images/edited.png');

        $this->service(
            $api,
            $this->mediaFetcher($http),
            $calculator,
            $cdn,
            $this->createMock(BillingService::class),
            $this->createMock(EntityManagerInterface::class),
            $model,
        )->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            $model,
            [
                'prompt' => 'Combine these',
                'images' => array_map(
                    static fn (string $png): UploadedFile => new UploadedFile(
                        (new StreamFactory())->createStream($png),
                        strlen($png),
                        UPLOAD_ERR_OK,
                        'reference.png',
                        'image/png',
                    ),
                    $pictures,
                ),
            ],
        );
        self::assertIsArray($sentData);

        return $sentData;
    }

    /** A one-pixel PNG whose bytes differ with $shade. */
    private static function pixel(int $shade): string
    {
        $image = imagecreatetruecolor(1, 1);
        imagesetpixel($image, 0, 0, (int) imagecolorallocate($image, $shade * 10, 0, 0));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public function testInvalidProviderResponseReleasesReservedCredit(): void
    {
        $model = new Model('xai/grok-imagine-image');
        $workspace = $this->createMock(WorkspaceEntity::class);
        $api = $this->createMock(Client::class);
        $api->method('sendRequest')->willReturn($this->jsonResponse([]));
        $estimate = new CreditCount(1);
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('estimate')->willReturn($estimate);
        $billing = $this->createMock(BillingService::class);
        $billing
            ->expects(self::once())
            ->method('reserve')
            ->with($workspace, $estimate, $model);
        $billing
            ->expects(self::once())
            ->method('release')
            ->with($workspace, $estimate, $model);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $this->expectException(DomainException::class);
        $this->service(
            $api,
            $this->inertMediaFetcher(),
            $calculator,
            $this->createMock(CdnInterface::class),
            $billing,
            $em,
            $model,
        )->generateImage(
            $workspace,
            $this->createMock(UserEntity::class),
            $model,
            ['prompt' => 'prompt'],
        );
    }

    private function service(
        Client $api,
        ProviderMediaFetcher $mediaFetcher,
        CostCalculator $calculator,
        CdnInterface $cdn,
        BillingService $billing,
        EntityManagerInterface $em,
        Model $model,
    ): ImageService {
        $registry = (new ReflectionClass(ModelRegistry::class))
            ->newInstanceWithoutConstructor();
        $service = new ImageService(
            $api,
            $mediaFetcher,
            new ProviderResponseReader(),
            $calculator,
            $cdn,
            $registry,
            $billing,
            $em,
        );
        $models = new ReflectionProperty(AbstractBaseService::class, 'models');
        $models->setAccessible(true);
        $models->setValue($service, [$model->value => []]);

        return $service;
    }

    private function mediaFetcher(MockHttpClient $http): ProviderMediaFetcher
    {
        $resolver = new class implements DnsResolverInterface {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        };

        return new ProviderMediaFetcher(
            new PublicHttpFetcher(
                $http,
                new WebResearchUrlGuard($resolver),
            ),
            true,
        );
    }

    private function inertMediaFetcher(): ProviderMediaFetcher
    {
        return $this->mediaFetcher(new MockHttpClient(
            static fn (): never => throw new \LogicException(
                'Provider media fetch was not expected.',
            ),
        ));
    }

    private function uploadedPng(): UploadedFile
    {
        return new UploadedFile(
            (new StreamFactory())->createStream(self::pngBytes()),
            strlen(self::pngBytes()),
            UPLOAD_ERR_OK,
            'reference.png',
            'image/png',
        );
    }

    private function jsonResponse(array $payload): Response
    {
        $response = (new Response())->withHeader(
            'Content-Type',
            'application/json',
        );
        $response->getBody()->write(json_encode(
            $payload,
            JSON_THROW_ON_ERROR,
        ));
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
