<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\ProviderNetwork\AuthenticatedProviderRequestPolicy;
use Ai\Infrastructure\Services\StabilityAi\Client;
use Ai\Infrastructure\Services\StabilityAi\ImageGeneratorService;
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
use ReflectionProperty;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Recette #445: Stable Image Ultra takes one starting image and a strength
 * (docs.stability.ai/api-reference/generate/stable-image-ultra, read
 * 2026-11-27: `image` binary, `strength` 0..1 required with `image`, 8 credits
 * per result whatever the input). Only the HTTP boundary is stubbed.
 */
final class StabilityUltraReferenceTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $sent = [];

    /** @var list<float> credits reserved */
    private array $reserved = [];

    public function testTheImageAndTheStrengthAreSentAsMultipartParts(): void
    {
        $picture = self::picture(3);

        $this->generate(['prompt' => 'a cat', 'strength' => '0.3'], [$picture]);

        self::assertCount(1, $this->sent);
        $request = $this->sent[0];
        self::assertSame('/v2beta/stable-image/generate/ultra', $request->getUri()->getPath());
        self::assertStringStartsWith('multipart/form-data', $request->getHeaderLine('Content-Type'));

        $parts = self::parts($request);
        self::assertSame(['prompt', 'image', 'strength'], array_keys($parts));
        // The file part carries the picture itself, a filename and its type.
        self::assertSame($picture, $parts['image']['body']);
        self::assertStringContainsString('filename="provider-image.png"', $parts['image']['headers']);
        self::assertStringContainsString('image/png', $parts['image']['headers']);
        self::assertSame('0.3', $parts['strength']['body']);
        self::assertSame('a cat', $parts['prompt']['body']);
    }

    public function testWithoutImageTheRequestIsWhatItAlwaysWas(): void
    {
        $this->generate([
            'prompt' => 'a cat',
            'negative_prompt' => 'blur',
            'aspect_ratio' => '16:9',
            'style' => 'anime',
            // A strength left over from another model means nothing without an image.
            'strength' => '0.3',
        ], []);

        $parts = self::parts($this->sent[0]);
        self::assertSame(['prompt', 'negative_prompt', 'aspect_ratio', 'style_preset'], array_keys($parts));
        self::assertSame('a cat', $parts['prompt']['body']);
        self::assertSame('blur', $parts['negative_prompt']['body']);
        self::assertSame('16:9', $parts['aspect_ratio']['body']);
        self::assertSame('anime', $parts['style_preset']['body']);
        self::assertStringNotContainsString('filename=', (string) $this->sent[0]->getBody());
    }

    public function testStrengthDefaultsWhenAnImageIsSentWithoutOne(): void
    {
        $this->generate(['prompt' => 'a cat'], [self::picture(1)]);

        self::assertSame('0.5', self::parts($this->sent[0])['strength']['body']);
    }

    /** @return array<string,array{mixed}> */
    public static function badStrengths(): array
    {
        return [
            'above one' => [1.5],
            'below zero' => [-0.1],
            'not a number' => ['strong'],
        ];
    }

    /** @dataProvider badStrengths */
    public function testAStrengthOutsideZeroToOneIsRefusedBeforeAnyReservation(mixed $strength): void
    {
        try {
            $this->generate(['prompt' => 'a cat', 'strength' => $strength], [self::picture(1)]);
            self::fail('The strength should have been refused.');
        } catch (DomainException) {
            self::assertSame([], $this->sent);
            self::assertSame([], $this->reserved);
        }
    }

    public function testTheBoundsOfTheRangeAreAccepted(): void
    {
        foreach (['0', '1'] as $strength) {
            $this->generate(['prompt' => 'a cat', 'strength' => $strength], [self::picture(1)]);
            self::assertSame($strength, self::parts($this->sent[0])['strength']['body']);
        }
    }

    public function testTwoImagesAreRefusedBeforeAnyReservationOrRequest(): void
    {
        try {
            $this->generate(['prompt' => 'a cat'], [self::picture(1), self::picture(2)]);
            self::fail('Two images should have been refused.');
        } catch (DomainException) {
            self::assertSame([], $this->sent);
            self::assertSame([], $this->reserved);
        }
    }

    public function testOtherStabilityModelsDoNotSendTheImage(): void
    {
        $this->generate(['prompt' => 'a cat', 'strength' => '0.3'], [self::picture(1)], 'sd-core');

        $parts = self::parts($this->sent[0]);
        self::assertSame('/v2beta/stable-image/generate/core', $this->sent[0]->getUri()->getPath());
        self::assertSame(['prompt'], array_keys($parts));
    }

    public function testTheImageDoesNotChangeTheReservation(): void
    {
        $this->generate(['prompt' => 'a cat'], []);
        $without = $this->reserved;
        $this->generate(['prompt' => 'a cat', 'strength' => '0.3'], [self::picture(1)]);

        // 8 credits per Ultra result, with or without an input image (price page).
        self::assertSame([8.0], $without);
        self::assertSame($without, $this->reserved);
    }

    /** @return array<string,array{string}> */
    public static function acceptedFormats(): array
    {
        $cards = self::card();
        $mimes = $cards['config']['images']['mime'];

        return array_combine($mimes, array_map(static fn (string $m): array => [$m], $mimes));
    }

    /** @dataProvider acceptedFormats */
    public function testEveryFormatTheCardListsReachesTheProvider(string $mime): void
    {
        $bytes = self::encode($mime);

        $this->generate(['prompt' => 'a cat'], [$bytes], 'sd-ultra', $mime);

        self::assertSame($bytes, self::parts($this->sent[0])['image']['body']);
        self::assertStringContainsString($mime, self::parts($this->sent[0])['image']['headers']);
    }

    public function testTheCardLimitIsWhatTheAdapterAccepts(): void
    {
        $card = self::card();
        $limit = $card['config']['images']['limit'];
        self::assertSame(1, $limit);

        $this->generate(['prompt' => 'a cat'], array_map(
            static fn (int $i): string => self::picture($i),
            range(1, $limit),
        ));
        self::assertArrayHasKey('image', self::parts($this->sent[0]));

        $this->expectException(DomainException::class);
        $this->generate(['prompt' => 'a cat'], array_map(
            static fn (int $i): string => self::picture($i),
            range(1, $limit + 1),
        ));
    }

    public function testTheStrengthTheCardOffersIsTheRangeTheProviderTakes(): void
    {
        $fields = array_values(array_filter(
            self::card()['config']['params'],
            static fn (array $field): bool => $field['key'] === 'strength',
        ));

        self::assertCount(1, $fields);
        self::assertSame(0, $fields[0]['min']);
        self::assertSame(1, $fields[0]['max']);
        self::assertSame('number', $fields[0]['type']);
        // Shown in Create: not tied to the Edit workflow.
        self::assertArrayNotHasKey('workflows', $fields[0]);
    }

    public function testTheCardIsNotOfferedForEditing(): void
    {
        $product = self::card()['config']['product'];

        // The Edit action sends `source_image_id`, which this adapter cannot use.
        self::assertSame(['image.create'], $product['workflows']);
        self::assertNotContains('image-edit', $product['features']);
    }

    /** @return array<string,array{string}> */
    public static function librarySourceFields(): array
    {
        return [
            'source_image_url' => ['source_image_url'],
            'source_image_object_key' => ['source_image_object_key'],
        ];
    }

    /** @dataProvider librarySourceFields */
    public function testALibrarySourceImageIsRefusedNotRunAsTextToImage(string $field): void
    {
        try {
            $this->generate(['prompt' => 'a cat', $field => 'https://cdn.test/u/a.png'], []);
            self::fail('A source image should have been refused.');
        } catch (DomainException) {
            self::assertSame([], $this->sent);
            self::assertSame([], $this->reserved);
        }
    }

    /** @return array<string,array{array<string,string>}> */
    public static function sourcesAsImagesApiWritesThem(): array
    {
        // A stored object key is a path, never a URL (ImagesApi::resolveSourceImage).
        return [
            'an object key alone' => [['source_image_object_key' => 'workspaces/ws-1/u/source.png']],
            'every field the Edit action leads to' => [[
                'source_image_id' => '0b7c2f0e-6b1a-4d4e-9a55-3f1e2c9d8a10',
                'source_image_url' => 'https://cdn.test/workspaces/ws-1/u/source.png',
                'source_image_object_key' => 'workspaces/ws-1/u/source.png',
                'source_image_filename' => 'source.png',
                'source_image_content_type' => 'image/png',
                'source_image_target' => 'images',
            ]],
        ];
    }

    /**
     * @dataProvider sourcesAsImagesApiWritesThem
     * @param array<string,string> $source
     */
    public function testASourceImageInTheShapeImagesApiWritesIsRefusedBeforeAnyReservation(array $source): void
    {
        try {
            $this->generate(['prompt' => 'a cat'] + $source, []);
            self::fail('A source image should have been refused.');
        } catch (DomainException) {
            self::assertSame([], $this->sent);
            self::assertSame([], $this->reserved);
        }
    }

    /**
     * @param array<string,mixed> $params
     * @param list<string> $pictures image bytes, one upload each
     */
    private function generate(
        array $params,
        array $pictures,
        string $key = 'sd-ultra',
        string $mime = 'image/png',
    ): void {
        $this->sent = [];
        $this->reserved = [];
        $answer = self::picture(9);
        $http = new class ($this->sent, $answer) implements ClientInterface {
            /** @param list<RequestInterface> $sent */
            public function __construct(private array &$sent, private string $answer)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->sent[] = $request;
                $response = (new Response())->withHeader('Content-Type', 'application/json');
                $response->getBody()->write(json_encode(
                    ['image' => base64_encode($this->answer), 'finish_reason' => 'SUCCESS'],
                    JSON_THROW_ON_ERROR,
                ));
                $response->getBody()->rewind();

                return $response;
            }
        };
        $client = new Client(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            new AuthenticatedProviderRequestPolicy(),
            '1.0.0',
            'test-key-not-real',
        );

        $directory = [[
            'key' => 'stabilityai',
            'models' => array_map(
                static fn (array $card): array => ['enabled' => true] + $card,
                array_values(array_filter(
                    self::provider()['models'],
                    static fn (array $card): bool => $card['type'] === 'image',
                )),
            ),
        ]];
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn($directory);
        $calc = new CostCalculator($registry, ['sd-ultra' => 8, 'sd-core' => 3]);

        $billing = $this->createMock(BillingService::class);
        $billing->method('reserve')->willReturnCallback(
            function ($workspace, CreditCount $estimate): void {
                $this->reserved[] = (float) $estimate->value;
            },
        );

        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturn('u/out.png');
        $cdn->method('getUrl')->willReturn('https://cdn.test/u/out.png');
        $cdn->method('getAdapterLookupKey')->willReturn('local');

        $service = new ImageGeneratorService(
            $client,
            $calc,
            $cdn,
            $registry,
            $billing,
            $this->createMock(EntityManagerInterface::class),
            true,
        );
        self::assertTrue($service->supportsModel(new Model($key)));

        $extension = explode('/', $mime)[1] === 'jpeg' ? 'jpg' : explode('/', $mime)[1];
        $images = [];
        foreach ($pictures as $i => $bytes) {
            $images[] = new UploadedFile(
                (new StreamFactory())->createStream($bytes),
                strlen($bytes),
                UPLOAD_ERR_OK,
                "ref$i.$extension",
                $mime,
            );
        }
        if ($images !== []) {
            $params['images'] = $images;
        }

        $service->generateImage(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model($key),
            $params,
        );
    }

    /** @return array<string,array{headers:string,body:string}> multipart parts by field name */
    private static function parts(RequestInterface $request): array
    {
        preg_match('/boundary=(.+)$/', $request->getHeaderLine('Content-Type'), $m);
        $parts = [];
        foreach (explode('--' . $m[1], (string) $request->getBody()) as $chunk) {
            if (!str_contains($chunk, 'Content-Disposition')) {
                continue;
            }
            [$headers, $body] = explode("\r\n\r\n", ltrim($chunk, "\r\n"), 2);
            preg_match('/name="([^"]+)"/', $headers, $name);
            $parts[$name[1]] = ['headers' => $headers, 'body' => substr($body, 0, -2)];
        }

        return $parts;
    }

    /** @return array<string,mixed> */
    private static function provider(): array
    {
        $registry = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        foreach ($registry['directory'] as $provider) {
            if ($provider['key'] === 'stabilityai') {
                return $provider;
            }
        }

        throw new \LogicException('No Stability provider in the registry.');
    }

    /** @return array<string,mixed> the sd-ultra card of the registry */
    private static function card(): array
    {
        foreach (self::provider()['models'] as $card) {
            if ($card['key'] === 'sd-ultra') {
                return $card;
            }
        }

        throw new \LogicException('No sd-ultra card in the registry.');
    }

    /** A small image of the given mime type, bytes differing with $shade. */
    private static function encode(string $mime, int $shade = 4): string
    {
        $image = imagecreatetruecolor(8, 8);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, $shade * 10, 20, 30));
        ob_start();
        match ($mime) {
            'image/jpeg' => imagejpeg($image),
            'image/webp' => imagewebp($image),
            default => imagepng($image),
        };

        return (string) ob_get_clean();
    }

    private static function picture(int $shade): string
    {
        return self::encode('image/png', $shade);
    }
}
