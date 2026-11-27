<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\InputMediaStore;
use Ai\Infrastructure\Services\OpenAi\Client;
use Ai\Infrastructure\Services\OpenAi\ImageService;
use Ai\Infrastructure\Services\ProviderNetwork\AuthenticatedProviderRequestPolicy;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use ReflectionClass;
use ReflectionProperty;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Helpers\ImageUploadHelper;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Recette #445: every reference image reaches OpenAI, one `image[]` part each
 * (provider doc: up to 16 images, repeated image[] parts).
 */
final class OpenAiImageReferencesTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $sent = [];

    /** @var array<string,string> */
    private array $stored = [];

    /** @return array<string,array{int}> */
    public static function counts(): array
    {
        return ['one' => [1], 'two' => [2], 'sixteen' => [16]];
    }

    /** @dataProvider counts */
    public function testEveryReferenceIsSentAsItsOwnImagePart(int $count): void
    {
        $this->generate($count);

        self::assertCount(1, $this->sent);
        $request = $this->sent[0];
        self::assertSame('/v1/images/edits', $request->getUri()->getPath());
        self::assertStringStartsWith('multipart/form-data', $request->getHeaderLine('Content-Type'));
        $body = (string) $request->getBody();
        self::assertSame($count, substr_count($body, 'name="image[]"'));
        // Each part carries the picture itself, not a stringified handle.
        self::assertSame($count, substr_count($body, self::png()));
        self::assertSame(1, substr_count($body, 'name="prompt"'));
        self::assertSame(1, substr_count($body, 'name="model"'));
    }

    public function testWithoutReferenceTheGenerationEndpointIsUsed(): void
    {
        $this->generate(0);

        self::assertSame('/v1/images/generations', $this->sent[0]->getUri()->getPath());
        self::assertStringNotContainsString('image[]', (string) $this->sent[0]->getBody());
    }

    public function testReferencesAreSentInTheOrderGivenEachOnce(): void
    {
        $pictures = [self::pixel(1), self::pixel(2), self::pixel(3)];

        $this->generate(3, $pictures);

        $body = (string) $this->sent[0]->getBody();
        $positions = [];
        foreach ($pictures as $picture) {
            self::assertSame(1, substr_count($body, $picture));
            $positions[] = strpos($body, $picture);
        }
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions);
    }

    /** @param list<string>|null $pictures PNG bytes per reference; the same pixel for all when null */
    private function generate(int $count, ?array $pictures = null): void
    {
        $this->sent = [];
        $png = self::png();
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
        $client = new Client(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            new AuthenticatedProviderRequestPolicy(),
            'test-key-not-real',
        );

        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturnCallback(
            static fn (string $ext): string => 'u/' . uniqid('', true) . '.' . $ext,
        );
        $cdn->method('getUrl')->willReturnCallback(static fn (string $key): string => 'https://cdn.test/' . $key);
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $cdn->method('write')->willReturnCallback(function (string $key, string $contents): void {
            $this->stored[$key] = $contents;
        });
        $cdn->method('readStream')->willReturnCallback(function (string $key) {
            $stream = fopen('php://temp', 'r+');
            fwrite($stream, $this->stored[$key]);
            rewind($stream);

            return $stream;
        });

        $calc = $this->createMock(CostCalculator::class);
        $calc->method('estimate')->willReturn(new CreditCount(1));
        $calc->method('calculate')->willReturn(new CreditCount(1));

        $registry = (new ReflectionClass(ModelRegistry::class))->newInstanceWithoutConstructor();
        $service = new ImageService(
            $client,
            $calc,
            $cdn,
            new InputMediaStore($cdn, new ImageUploadHelper()),
            $registry,
            $this->createMock(BillingService::class),
            $this->createMock(EntityManagerInterface::class),
        );
        $model = new Model('openai/gpt-image-2');
        $models = new ReflectionProperty(AbstractBaseService::class, 'models');
        $models->setAccessible(true);
        $models->setValue($service, [$model->value => []]);

        $images = [];
        for ($i = 0; $i < $count; $i++) {
            $bytes = $pictures[$i] ?? $png;
            $images[] = new UploadedFile(
                (new StreamFactory())->createStream($bytes),
                strlen($bytes),
                UPLOAD_ERR_OK,
                "ref$i.png",
                'image/png',
            );
        }

        $service->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            $model,
            ['prompt' => 'p', 'images' => $images],
        );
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

    private static function png(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );
    }
}
