<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\InputMediaStore;
use Ai\Infrastructure\Services\Luma\Client as LumaClient;
use Ai\Infrastructure\Services\Luma\ImageService as LumaImageService;
use Ai\Infrastructure\Services\OpenAi\Client as OpenAiClient;
use Ai\Infrastructure\Services\OpenAi\ImageService as OpenAiImageService;
use Ai\Infrastructure\Services\ProviderNetwork\AuthenticatedProviderRequestPolicy;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderSourceImage;
use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Ai\Infrastructure\Services\xAi\Client as XAiClient;
use Ai\Infrastructure\Services\xAi\ImageService as XAiImageService;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use DomainException;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use League\Flysystem\Visibility;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\ModelInputRefusedException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionProperty;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Helpers\ImageUploadHelper;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\HttpClient\MockHttpClient;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #701: « Edit » on an image made with a model used directly (OpenAI
 * gpt-image, xAI Grok, Luma Photon) ran a paid text-to-image that ignored the
 * image. ImagesApi hands the adapters the chosen output's object key
 * (`source_image_object_key`); each adapter now sends that image the way its
 * provider documents an edit. Two outputs sit in storage so a test sees which
 * one leaves.
 */
final class DirectProviderEditSourceTest extends TestCase
{
    /** @var array<string,string> */
    private array $stored = [];

    /** @var list<RequestInterface> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->stored = [
            'ws/out-1.png' => self::pixel(1),
            'ws/out-2.png' => self::pixel(2),
        ];
        $this->sent = [];
    }

    // OpenAI: POST /v1/images/edits, one `image[]` part per image.

    public function testOpenAiEditSendsTheChosenOutputToTheEditsEndpoint(): void
    {
        $billing = $this->billing(reserved: 1);

        $this->openAi($billing)->generateImage(
            $this->workspace(),
            $this->user(),
            new Model('openai/gpt-image-2'),
            ['prompt' => 'make it night', ...$this->source('ws/out-2.png')],
        );

        self::assertCount(1, $this->sent);
        $request = $this->sent[0];
        self::assertSame('/v1/images/edits', $request->getUri()->getPath());
        self::assertStringStartsWith('multipart/form-data', $request->getHeaderLine('Content-Type'));
        $body = (string) $request->getBody();
        self::assertSame(1, substr_count($body, 'name="image[]"'));
        self::assertSame(1, substr_count($body, self::pixel(2)), 'the chosen output leaves');
        self::assertSame(0, substr_count($body, self::pixel(1)), 'not the first output');
        self::assertStringContainsString('make it night', $body);
    }

    public function testOpenAiPutsTheImageToEditBeforeItsReferences(): void
    {
        $this->openAi($this->billing(reserved: 1))->generateImage(
            $this->workspace(),
            $this->user(),
            new Model('openai/gpt-image-2'),
            [
                'prompt' => 'p',
                ...$this->source('ws/out-2.png'),
                'images' => [$this->upload(self::pixel(7)), $this->upload(self::pixel(8))],
            ],
        );

        $body = (string) $this->sent[0]->getBody();
        self::assertSame(3, substr_count($body, 'name="image[]"'));
        $source = strpos($body, self::pixel(2));
        self::assertIsInt($source);
        self::assertLessThan(strpos($body, self::pixel(7)), $source);
        self::assertLessThan(strpos($body, self::pixel(8)), strpos($body, self::pixel(7)));
    }

    public function testOpenAiWithoutAnImageToEditStillGenerates(): void
    {
        $this->openAi($this->billing(reserved: 1))->generateImage(
            $this->workspace(),
            $this->user(),
            new Model('openai/gpt-image-2'),
            ['prompt' => 'p'],
        );

        self::assertSame('/v1/images/generations', $this->sent[0]->getUri()->getPath());
        self::assertStringNotContainsString('image[]', (string) $this->sent[0]->getBody());
    }

    public function testOpenAiRefusesAnImageToEditPastSixteenImagesBeforeReserving(): void
    {
        $images = array_map(fn() => $this->upload(self::pixel(3)), range(1, 16));

        $error = $this->refusal(fn() => $this->openAi($this->billing(reserved: 0))->generateImage(
            $this->workspace(),
            $this->user(),
            new Model('openai/gpt-image-2'),
            ['prompt' => 'p', ...$this->source('ws/out-2.png'), 'images' => $images],
        ));

        self::assertSame([], $this->sent);
        self::assertSame(
            'This model accepts at most 16 reference images.',
            ModelInputRefusedException::fromAdapter($error)?->getMessage(),
        );
    }

    public function testOpenAiTakesAnImageToEditBesideFifteenReferences(): void
    {
        $images = array_map(fn() => $this->upload(self::pixel(3)), range(1, 15));

        $this->openAi($this->billing(reserved: 1))->generateImage(
            $this->workspace(),
            $this->user(),
            new Model('openai/gpt-image-2'),
            ['prompt' => 'p', ...$this->source('ws/out-2.png'), 'images' => $images],
        );

        self::assertCount(1, $this->sent);
        self::assertSame('/v1/images/edits', $this->sent[0]->getUri()->getPath());
        self::assertSame(16, substr_count((string) $this->sent[0]->getBody(), 'name="image[]"'));
    }

    // xAI: POST /v1/images/edits, `image` (one) or `images` (several), each
    // `{url: data URI, type: image_url}`.

    public function testXaiEditSendsTheChosenOutputAsItsImage(): void
    {
        $data = null;
        $api = $this->createMock(XAiClient::class);
        $api->expects(self::once())->method('sendRequest')->willReturnCallback(
            static function (string $method, string $path, array $body) use (&$data): never {
                $data = [$method, $path, $body];
                throw new RuntimeException('stop after the request');
            },
        );

        $this->stopsAfterTheRequest(fn() => $this->xai($api, $this->billing(reserved: 1))->generateImage(
            $this->workspace(),
            $this->user(),
            new Model('xai/grok-imagine-image'),
            ['prompt' => 'make it night', ...$this->source('ws/out-2.png')],
        ));

        [$method, $path, $body] = $data;
        self::assertSame('POST', $method);
        self::assertSame('/v1/images/edits', $path);
        self::assertSame(
            ['url' => 'data:image/png;base64,' . base64_encode(self::pixel(2)), 'type' => 'image_url'],
            $body['image'],
        );
        self::assertArrayNotHasKey('images', $body);
        self::assertSame('make it night', $body['prompt']);
    }

    public function testXaiPutsTheImageToEditFirstOfItsImages(): void
    {
        $data = null;
        $api = $this->createMock(XAiClient::class);
        $api->method('sendRequest')->willReturnCallback(
            static function (string $method, string $path, array $body) use (&$data): never {
                $data = $body;
                throw new RuntimeException('stop after the request');
            },
        );

        $this->stopsAfterTheRequest(fn() => $this->xai($api, $this->billing(reserved: 1))->generateImage(
            $this->workspace(),
            $this->user(),
            new Model('xai/grok-imagine-image'),
            ['prompt' => 'p', ...$this->source('ws/out-2.png'), 'images' => [$this->upload(self::pixel(7))]],
        ));

        self::assertArrayNotHasKey('image', $data);
        self::assertSame(
            [
                'data:image/png;base64,' . base64_encode(self::pixel(2)),
                'data:image/png;base64,' . base64_encode(self::pixel(7)),
            ],
            array_column($data['images'], 'url'),
        );
    }

    /**
     * As many references as xAI takes, plus the image to edit: only counting
     * the image to edit puts the request past the limit.
     */
    public function testXaiCountsTheImageToEditInItsLimitBeforeReserving(): void
    {
        $limit = self::xaiLimit();
        $api = $this->createMock(XAiClient::class);
        $api->expects(self::never())->method('sendRequest');
        $images = array_map(fn() => $this->upload(self::pixel(3)), range(1, $limit));

        $error = $this->refusal(fn() => $this->xai($api, $this->billing(reserved: 0))->generateImage(
            $this->workspace(),
            $this->user(),
            new Model('xai/grok-imagine-image'),
            ['prompt' => 'p', ...$this->source('ws/out-2.png'), 'images' => $images],
        ));

        self::assertSame(
            'This model accepts at most ' . $limit . ' reference images.',
            ModelInputRefusedException::fromAdapter($error)?->getMessage(),
        );
    }

    public function testXaiTakesTheImageToEditBesideOneReferenceLessThanItsLimit(): void
    {
        $limit = self::xaiLimit();
        $data = null;
        $api = $this->createMock(XAiClient::class);
        $api->expects(self::once())->method('sendRequest')->willReturnCallback(
            static function (string $method, string $path, array $body) use (&$data): never {
                $data = $body;
                throw new RuntimeException('stop after the request');
            },
        );
        $images = array_map(fn() => $this->upload(self::pixel(3)), range(1, $limit - 1));

        $this->stopsAfterTheRequest(fn() => $this->xai($api, $this->billing(reserved: 1))->generateImage(
            $this->workspace(),
            $this->user(),
            new Model('xai/grok-imagine-image'),
            ['prompt' => 'p', ...$this->source('ws/out-2.png'), 'images' => $images],
        ));

        $urls = array_column($data['images'], 'url');
        self::assertCount($limit, $urls);
        self::assertSame('data:image/png;base64,' . base64_encode(self::pixel(2)), $urls[0]);
    }

    // Luma: `modify_image_ref` {url, weight}, a URL Luma can fetch.

    public function testLumaEditSendsTheChosenOutputAsTheImageToModify(): void
    {
        $body = null;
        $client = $this->createMock(LumaClient::class);
        $client->expects(self::once())->method('sendRequest')->willReturnCallback(
            static function (string $method, string $path, array $sent) use (&$body): never {
                $body = [$method, $path, $sent];
                throw new RuntimeException('stop after the request');
            },
        );
        $written = [];
        $cdn = $this->cdn();
        $cdn->method('generatePath')->willReturn('ws/input.png');
        $cdn->method('getTemporaryUrl')->willReturnCallback(static fn(string $key): string => 'https://cdn.test/' . $key);
        $cdn->expects(self::once())->method('write')->willReturnCallback(
            static function (string $key, string $contents, array $config = []) use (&$written): void {
                $written = [$key, $contents, $config];
            },
        );
        $cdn->expects(self::once())->method('delete')->with('provider-input/luma/ws/input.png');

        $this->stopsAfterTheRequest(fn() => $this->luma($client, $cdn, $this->billing(reserved: 1))->generateImage(
            $this->workspace(),
            $this->user(),
            new Model('luma/photon-1'),
            ['prompt' => 'make it night', ...$this->source('ws/out-2.png')],
        ));

        [$method, $path, $sent] = $body;
        self::assertSame('POST', $method);
        self::assertSame('/dream-machine/v1/generations/image', $path);
        self::assertSame(
            ['url' => 'https://cdn.test/provider-input/luma/ws/input.png', 'weight' => 1],
            $sent['modify_image_ref'],
        );
        self::assertSame('make it night', $sent['prompt']);
        self::assertSame('provider-input/luma/ws/input.png', $written[0]);
        self::assertSame(self::pixel(2), $written[1], 'the chosen output is what Luma reads');
        self::assertSame(Visibility::PUBLIC, $written[2]['visibility'] ?? null);
    }

    public function testLumaRefusesAReferenceBesideTheImageToEditBeforeReserving(): void
    {
        $client = $this->createMock(LumaClient::class);
        $client->expects(self::never())->method('sendRequest');

        $error = $this->refusal(fn() => $this->luma($client, $this->cdn(), $this->billing(reserved: 0))->generateImage(
            $this->workspace(),
            $this->user(),
            new Model('luma/photon-1'),
            ['prompt' => 'p', ...$this->source('ws/out-2.png'), 'images' => [$this->upload(self::pixel(7))]],
        ));

        self::assertSame(
            'This model accepts only one reference image.',
            ModelInputRefusedException::fromAdapter($error)?->getMessage(),
        );
    }

    public function testLumaDeletesTheTemporaryCopyOnceLumaHasAnswered(): void
    {
        $client = $this->createMock(LumaClient::class);
        $client->expects(self::once())->method('sendRequest')->willReturnCallback(static function (): Response {
            $response = (new Response())->withHeader('Content-Type', 'application/json');
            $response->getBody()->write('{}');
            $response->getBody()->rewind();

            return $response;
        });
        $cdn = $this->cdn();
        $cdn->method('generatePath')->willReturn('ws/input.png');
        $cdn->method('getTemporaryUrl')->willReturnCallback(static fn(string $key): string => 'https://cdn.test/' . $key);
        $cdn->expects(self::once())->method('write');
        $cdn->expects(self::once())->method('delete')->with('provider-input/luma/ws/input.png');

        try {
            $this->luma($client, $cdn, $this->billing(reserved: 1))->generateImage(
                $this->workspace(),
                $this->user(),
                new Model('luma/photon-1'),
                ['prompt' => 'p', ...$this->source('ws/out-2.png')],
            );
            self::fail('An answer without an image was expected to stop the run.');
        } catch (ApiException $error) {
            self::assertSame('Luma did not return a usable image URL.', $error->getMessage());
        }
    }

    public function testAnImageToEditPastTwentyFiveMegabytesIsRefusedBeforeReserving(): void
    {
        $this->stored['ws/huge.png'] = str_repeat("\0", 25 * 1024 * 1024 + 1);
        $client = $this->createMock(LumaClient::class);
        $client->expects(self::never())->method('sendRequest');

        try {
            $this->luma($client, $this->cdn(), $this->billing(reserved: 0))->generateImage(
                $this->workspace(),
                $this->user(),
                new Model('luma/photon-1'),
                ['prompt' => 'p', ...$this->source('ws/huge.png')],
            );
            self::fail('A source past 25 MB must be refused.');
        } catch (ApiException $error) {
            self::assertSame('The stored provider source is too large.', $error->getMessage());
        }
    }

    // An image to edit kept in another storage: only its URL reaches the
    // adapter, which refuses before reserving instead of dropping it.

    /** @dataProvider providers */
    public function testAnImageToEditOutsideStorageIsRefusedBeforeReserving(string $provider): void
    {
        $params = [
            'prompt' => 'p',
            'source_image_id' => '00000000-0000-4000-8000-000000000001',
            'source_image_url' => 'https://elsewhere.test/out.png',
            'source_image_target' => 'images',
        ];
        $billing = $this->billing(reserved: 0);
        $generate = match ($provider) {
            'openai' => fn() => $this->openAi($billing)
                ->generateImage($this->workspace(), $this->user(), new Model('openai/gpt-image-2'), $params),
            'xai' => fn() => $this->xai($this->createMock(XAiClient::class), $billing)
                ->generateImage($this->workspace(), $this->user(), new Model('xai/grok-imagine-image'), $params),
            'luma' => fn() => $this->luma($this->createMock(LumaClient::class), $this->cdn(), $billing)
                ->generateImage($this->workspace(), $this->user(), new Model('luma/photon-1'), $params),
        };

        $error = $this->refusal($generate);

        self::assertSame(ProviderSourceImage::NOT_IN_STORAGE, $error->getMessage());
        self::assertSame(
            'This model can’t read the image to edit. Attach it as a reference instead.',
            ModelInputRefusedException::fromAdapter($error)?->getMessage(),
        );
        self::assertSame([], $this->sent);
    }

    /** @return array<string,array{string}> */
    public static function providers(): array
    {
        return ['OpenAI' => ['openai'], 'xAI' => ['xai'], 'Luma' => ['luma']];
    }

    /** What ImagesApi::resolveSourceImage writes for a file in this site's storage. */
    private function source(string $key): array
    {
        return [
            'source_image_id' => '00000000-0000-4000-8000-000000000001',
            'source_image_object_key' => $key,
            'source_image_filename' => basename($key),
            'source_image_content_type' => 'image/png',
            'source_image_url' => 'https://cdn.test/' . $key,
            'source_image_target' => 'images',
        ];
    }

    private function refusal(callable $generate): DomainException
    {
        try {
            $generate();
        } catch (DomainException $error) {
            return $error;
        }

        self::fail('The adapter was expected to refuse the request.');
    }

    private function stopsAfterTheRequest(callable $generate): void
    {
        try {
            $generate();
            self::fail('The stubbed provider was expected to stop the run.');
        } catch (RuntimeException $error) {
            self::assertSame('stop after the request', $error->getMessage());
        }
    }

    private function billing(int $reserved): BillingService
    {
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::exactly($reserved))->method('reserve');
        $billing->expects(self::exactly($reserved))->method('release');

        return $billing;
    }

    /** @return CdnInterface&\PHPUnit\Framework\MockObject\MockObject */
    private function cdn(): CdnInterface
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('readStream')->willReturnCallback(function (string $key) {
            if (!isset($this->stored[$key])) {
                throw new RuntimeException('not stored: ' . $key);
            }
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, $this->stored[$key]);
            rewind($stream);

            return $stream;
        });

        return $cdn;
    }

    private function openAi(BillingService $billing): OpenAiImageService
    {
        $png = self::pixel(9);
        $http = new class ($this->sent, $png) implements ClientInterface {
            /** @param list<RequestInterface> $sent */
            public function __construct(private array &$sent, private string $png)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->sent[] = $request;
                $response = (new Response())->withHeader('Content-Type', 'application/json');
                $response->getBody()->write(json_encode([
                    'data' => [['b64_json' => base64_encode($this->png)]],
                    'usage' => [
                        'input_tokens_details' => ['text_tokens' => 1, 'image_tokens' => 1],
                        'output_tokens' => 1,
                    ],
                ], JSON_THROW_ON_ERROR));
                $response->getBody()->rewind();

                return $response;
            }
        };
        $client = new OpenAiClient(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            new AuthenticatedProviderRequestPolicy(),
            'test-key-not-real',
        );

        $cdn = $this->cdn();
        $cdn->method('generatePath')->willReturnCallback(
            static fn(string $ext): string => 'u/' . uniqid('', true) . '.' . $ext,
        );
        $cdn->method('getTemporaryUrl')->willReturnCallback(static fn(string $key): string => 'https://cdn.test/' . $key);
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $cdn->method('write')->willReturnCallback(function (string $key, string $contents): void {
            $this->stored[$key] = $contents;
        });

        $service = new OpenAiImageService(
            $client,
            $this->calculator(),
            $cdn,
            new InputMediaStore($cdn, new ImageUploadHelper()),
            $this->registry(),
            $billing,
            $this->createMock(EntityManagerInterface::class),
        );
        $this->supports($service, 'openai/gpt-image-2');

        return $service;
    }

    private function xai(XAiClient $api, BillingService $billing): XAiImageService
    {
        $resolver = new class implements DnsResolverInterface {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        };
        $service = new XAiImageService(
            $api,
            new ProviderMediaFetcher(
                new PublicHttpFetcher(
                    new MockHttpClient(static fn(): never => throw new \LogicException('No fetch expected.')),
                    new WebResearchUrlGuard($resolver),
                ),
                true,
            ),
            new ProviderResponseReader(),
            $this->calculator(),
            $this->cdn(),
            $this->registry(),
            $billing,
            $this->createMock(EntityManagerInterface::class),
        );
        $this->supports($service, 'xai/grok-imagine-image');

        return $service;
    }

    private function luma(LumaClient $client, CdnInterface $cdn, BillingService $billing): LumaImageService
    {
        return new LumaImageService(
            $client,
            (new ReflectionClass(ProviderMediaFetcher::class))->newInstanceWithoutConstructor(),
            $this->calculator(),
            $cdn,
            $billing,
            $this->createMock(EntityManagerInterface::class),
            true,
        );
    }

    private function calculator(): CostCalculator
    {
        $calc = $this->createMock(CostCalculator::class);
        $calc->method('estimate')->willReturn(new CreditCount(1));
        $calc->method('calculate')->willReturn(new CreditCount(1));

        return $calc;
    }

    private function registry(): ModelRegistry
    {
        return (new ReflectionClass(ModelRegistry::class))->newInstanceWithoutConstructor();
    }

    private function supports(AbstractBaseService $service, string $model): void
    {
        $models = new ReflectionProperty(AbstractBaseService::class, 'models');
        $models->setAccessible(true);
        $models->setValue($service, [$model => []]);
    }

    private function workspace(): WorkspaceEntity
    {
        return $this->createMock(WorkspaceEntity::class);
    }

    private function user(): UserEntity
    {
        return $this->createMock(UserEntity::class);
    }

    private function upload(string $bytes): UploadedFile
    {
        return new UploadedFile(
            (new StreamFactory())->createStream($bytes),
            strlen($bytes),
            UPLOAD_ERR_OK,
            'reference.png',
            'image/png',
        );
    }

    /** xAI's own limit: 3 on this branch, 5 once #711 is merged. */
    private static function xaiLimit(): int
    {
        $limit = (new ReflectionClassConstant(XAiImageService::class, 'MAX_REFERENCE_IMAGES'))->getValue();
        self::assertIsInt($limit);
        self::assertGreaterThan(1, $limit);

        return $limit;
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
}
