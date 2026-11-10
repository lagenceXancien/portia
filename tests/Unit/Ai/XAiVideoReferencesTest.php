<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\xAi\Client;
use Ai\Infrastructure\Services\xAi\VideoService;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Presentation\Security\CanonicalPublicUrl;
use ReflectionClass;
use ReflectionProperty;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * B3 (02/11): the reference inputs xAI's /v1/videos/generations accepts.
 *
 * Each case runs the real xAI VideoService on the real card from
 * config/registry/base.json; only the HTTP client, billing and Doctrine are
 * stubbed. Pictures are told apart by their width (1px, 2px, 3px…), so the
 * assertions read the order xAI receives them in.
 */
final class XAiVideoReferencesTest extends TestCase
{
    /** @var array<string,mixed>|null */
    private ?array $sentBody = null;
    /** @var array<string,mixed>|null */
    private ?array $estimatedParams = null;

    public function testGrok15SendsTaggedPicturesAsReferenceImagesAt720p(): void
    {
        $entity = $this->generate('grok-imagine-video-1.5', [
            'prompt' => '@image1 wears the jacket of @Image3, next to #image2',
            'resolution' => '1080p',
            'duration' => 12,
            'frames' => $this->pictures(3),
        ]);

        $body = $this->sentBody;
        self::assertSame([1, 2, 3], $this->widths($body['reference_images'] ?? []));
        self::assertArrayNotHasKey('image', $body);
        self::assertArrayNotHasKey('last_frame', $body);
        self::assertSame('<IMAGE_0> wears the jacket of <IMAGE_2>, next to <IMAGE_1>', $body['prompt']);
        // References render at 720p at most on xAI; 15 s on 1.5.
        self::assertSame('720p', $body['resolution']);
        self::assertSame(12, $body['duration']);
        self::assertSame('grok-imagine-video-1.5', $body['model']);
        self::assertSame(3, $entity->getMeta('input_image_count'));
        // Credits are reserved for what xAI renders, not the 1080p asked.
        self::assertSame('720p', $this->estimatedParams['resolution'] ?? null);
        // VideoUploadProcessor settles the bill from these request params.
        self::assertSame('720p', $entity->getRequestParams()->resolution ?? null);
    }

    public function testGrok15PinsTwoUntaggedPicturesAsFirstAndLastFrame(): void
    {
        $entity = $this->generate('grok-imagine-video-1.5', [
            'prompt' => 'The flower opens',
            'resolution' => '1080p',
            'frames' => $this->pictures(2),
        ]);

        $body = $this->sentBody;
        self::assertSame([1], $this->widths([$body['image'] ?? null]));
        self::assertSame([2], $this->widths([$body['last_frame'] ?? null]));
        self::assertArrayNotHasKey('reference_images', $body);
        self::assertSame('1080p', $body['resolution']);
        self::assertSame(2, $entity->getMeta('input_image_count'));
    }

    public function testGrok15TurnsASingleTaggedPictureIntoAReference(): void
    {
        // Untagged, the same picture stays the start frame it always was.
        $this->generate('grok-imagine-video-1.5', [
            'prompt' => 'The camera pulls back',
            'frames' => $this->pictures(1),
        ]);
        self::assertSame([1], $this->widths([$this->sentBody['image'] ?? null]));
        self::assertArrayNotHasKey('reference_images', $this->sentBody);

        $this->generate('grok-imagine-video-1.5', [
            'prompt' => '@image1 walks into a bar',
            'frames' => $this->pictures(1),
        ]);

        self::assertSame([1], $this->widths($this->sentBody['reference_images'] ?? []));
        self::assertArrayNotHasKey('image', $this->sentBody);
        self::assertSame('<IMAGE_0> walks into a bar', $this->sentBody['prompt']);

        // A capital letter, as a hand-typed prompt may have, is still a tag.
        $this->generate('grok-imagine-video-1.5', [
            'prompt' => '@Image1 walks into a bar',
            'frames' => $this->pictures(1),
        ]);

        self::assertSame([1], $this->widths($this->sentBody['reference_images'] ?? []));
        self::assertArrayNotHasKey('image', $this->sentBody);
        self::assertSame('<IMAGE_0> walks into a bar', $this->sentBody['prompt']);
    }

    public function testGrok15LiteKeepsOneStartFrameAndTakesNoReferences(): void
    {
        // xAI's Lite supports neither references nor a last frame.
        $entity = $this->generate('grok-imagine-video-1.5-lite', [
            'prompt' => '@image1 and @image2 dance',
            'resolution' => '1080p',
            'frames' => $this->pictures(2),
        ]);

        $body = $this->sentBody;
        self::assertSame([1], $this->widths([$body['image'] ?? null]));
        self::assertArrayNotHasKey('reference_images', $body);
        self::assertArrayNotHasKey('last_frame', $body);
        self::assertSame('@image1 and @image2 dance', $body['prompt']);
        self::assertSame('1080p', $body['resolution']);
        self::assertSame(1, $entity->getMeta('input_image_count'));
    }

    public function testAFrameThatIsNotAnUploadIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Invalid video frame upload.');

        $this->generate('grok-imagine-video-1.5', [
            'prompt' => 'A crowd',
            'frames' => [...$this->pictures(1), 'https://example.test/picture.png'],
        ], false);
    }

    public function testGrok15SendsAtMostFourteenReferences(): void
    {
        $entity = $this->generate('grok-imagine-video-1.5', [
            'prompt' => 'A crowd',
            'frames' => $this->pictures(15),
        ]);

        self::assertSame(range(1, 14), $this->widths($this->sentBody['reference_images'] ?? []));
        self::assertSame(14, $entity->getMeta('input_image_count'));
    }

    public function testGrokVideoSendsSeveralPicturesAsReferencesWithinTenSeconds(): void
    {
        $entity = $this->generate('grok-imagine-video', [
            'prompt' => 'Two friends on a bench',
            'duration' => 15,
            'frames' => $this->pictures(2),
        ]);

        $body = $this->sentBody;
        // No last frame on this model: a second picture can only be a reference.
        self::assertSame([1, 2], $this->widths($body['reference_images'] ?? []));
        self::assertArrayNotHasKey('image', $body);
        self::assertArrayNotHasKey('last_frame', $body);
        self::assertSame(10, $body['duration']);
        self::assertSame(10, $this->estimatedParams['duration'] ?? null);
        self::assertSame(10, $entity->getRequestParams()->duration ?? null);
        self::assertSame('grok-imagine-video', $body['model']);

        // One untagged picture is still a start frame, and keeps its 15 s.
        $this->generate('grok-imagine-video', [
            'prompt' => 'The sea at dawn',
            'duration' => 15,
            'frames' => $this->pictures(1),
        ]);
        self::assertSame([1], $this->widths([$this->sentBody['image'] ?? null]));
        self::assertArrayNotHasKey('reference_images', $this->sentBody);
        self::assertSame(15, $this->sentBody['duration']);
    }

    public function testGrokVideoSendsAtMostSevenReferences(): void
    {
        $this->generate('grok-imagine-video', [
            'prompt' => '@image1 and friends',
            'frames' => $this->pictures(9),
        ]);

        self::assertSame(range(1, 7), $this->widths($this->sentBody['reference_images'] ?? []));
    }

    /** @param array<string,mixed> $params */
    private function generate(string $key, array $params, bool $reachesXai = true): VideoEntity
    {
        $model = new Model($key);
        $api = $this->createMock(Client::class);
        $api
            ->expects($reachesXai ? self::once() : self::never())
            ->method('sendRequest')
            ->willReturnCallback(function (string $method, string $path, array $body): Response {
                self::assertSame('POST', $method);
                self::assertSame('/v1/videos/generations', $path);
                $this->sentBody = $body;

                return $this->jsonResponse(['request_id' => 'request-ref-1']);
            });
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('estimate')->willReturnCallback(
            function (Model $model, ?int $opt = null, ?array $params = null): CreditCount {
                $this->estimatedParams = $params;

                return new CreditCount(1);
            },
        );
        $registry = (new ReflectionClass(ModelRegistry::class))->newInstanceWithoutConstructor();
        $service = new VideoService(
            $api,
            $calculator,
            $registry,
            $this->createMock(BillingService::class),
            $this->createMock(EntityManagerInterface::class),
            new CanonicalPublicUrl('app.avatawork.test', true),
            'xai-webhook-secret',
            true,
        );
        $models = new ReflectionProperty(AbstractBaseService::class, 'models');
        $models->setAccessible(true);
        $models->setValue($service, [$key => $this->card($key)]);

        return $service->generateVideo(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            $model,
            $params,
        );
    }

    /** @return array<string,mixed> */
    private function card(string $key): array
    {
        $registry = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        foreach ($registry['directory'] as $service) {
            if (($service['key'] ?? null) !== 'xai') {
                continue;
            }
            foreach ($service['models'] as $card) {
                if ($card['key'] === $key) {
                    return $card;
                }
            }
        }

        self::fail("No xAI card $key in base.json.");
    }

    /** @return list<UploadedFile> */
    private function pictures(int $count): array
    {
        $pictures = [];
        for ($width = 1; $width <= $count; $width++) {
            $image = imagecreatetruecolor($width, 1);
            ob_start();
            imagepng($image);
            $bytes = (string) ob_get_clean();
            $pictures[] = new UploadedFile(
                (new StreamFactory())->createStream($bytes),
                strlen($bytes),
                UPLOAD_ERR_OK,
                "picture-$width.png",
                'image/png',
            );
        }

        return $pictures;
    }

    /**
     * @param array<mixed> $images
     * @return list<int>
     */
    private function widths(array $images): array
    {
        return array_map(static function (mixed $image): int {
            self::assertIsArray($image);
            $url = (string) ($image['url'] ?? '');
            self::assertStringStartsWith('data:image/png;base64,', $url);
            $size = getimagesizefromstring((string) base64_decode(substr($url, 22), true));

            return (int) ($size[0] ?? 0);
        }, array_values($images));
    }

    private function jsonResponse(array $payload): Response
    {
        $response = (new Response())->withHeader('Content-Type', 'application/json');
        $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));
        $response->getBody()->rewind();

        return $response;
    }
}
