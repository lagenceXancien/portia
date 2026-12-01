<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\Clipdrop\ImageGeneratorService as ClipdropImageService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalClient;
use Ai\Infrastructure\Services\FalAi\Helper;
use Ai\Infrastructure\Services\FalAi\ImageGeneratorService as FalImageService;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Ai\Infrastructure\Services\FalAi\VideoService as FalVideoService;
use Ai\Infrastructure\Services\InputMediaStore;
use Ai\Infrastructure\Services\OpenAi\Client as OpenAiClient;
use Ai\Infrastructure\Services\OpenAi\ImageService as OpenAiImageService;
use Ai\Infrastructure\Services\OpenAi\VideoService as OpenAiVideoService;
use Billing\Domain\Services\BillingService;
use Billing\Domain\Services\ByokCreditEligibility;
use Billing\Domain\Services\UsageWindowService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Helpers\ImageUploadHelper;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * A generation reserves its estimate, then prepares its inputs and calls the
 * provider. Whatever fails between the reservation and the provider accepting
 * the job must hand the credits back exactly once, and the hand-back must be
 * written: an error response discards every unflushed change (#700).
 *
 * The real adapters run here; only the HTTP client and the storage are stubbed.
 */
final class GenerationReservationReleaseTest extends TestCase
{
    /** Credits another job in flight holds on the same workspace. */
    private const OTHER_JOB = 7.0;

    /** Credit rates of the models used here, so that every estimate is above zero. */
    private const RATES = [
        'fal-ai/flux-2' => 2,
        'krea/v2/medium/text-to-image' => 2,
        'fal-ai/veo3.1/fast' => 2,
        'gpt-image-1' => 2,
        'gpt-image-1-output' => 2,
        'sora-2' => 2,
        'clipdrop' => 2,
    ];

    /** @var list<float> allocated credits each time the workspace was written */
    private array $flushed = [];

    /** @var list<string> "METHOD url" of every HTTP call that reached the stub */
    private array $calls = [];

    // ---------------------------------------------------------------- fal image

    public function testFalImageWithAFileThatIsNotAnImageKeepsNothingReserved(): void
    {
        $ws = $this->workspace();

        $this->expectFailure(fn () => $this->falImage($ws)->generateImage(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('fal-ai/flux-2'),
            ['prompt' => 'A red bicycle', 'images' => [$this->upload('notes.txt', 'hello', 'text/plain')]],
        ));

        $this->assertOnlyTheOtherJobIsReserved($ws);
        self::assertSame([], $this->calls, 'Nothing reaches fal for a refused file.');
    }

    public function testFalImageWithPngBytesThatAreNotAnImageKeepsNothingReserved(): void
    {
        $ws = $this->workspace();

        $this->expectFailure(fn () => $this->falImage($ws)->generateImage(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('fal-ai/flux-2'),
            ['prompt' => 'A red bicycle', 'images' => [$this->upload('photo.png', 'not an image at all', 'image/png')]],
        ));

        $this->assertOnlyTheOtherJobIsReserved($ws);
        self::assertSame([], $this->calls);
    }

    public function testFalImageWhoseUploadFailsOnTheNetworkKeepsNothingReserved(): void
    {
        $ws = $this->workspace();
        $http = function (RequestInterface $request): ResponseInterface {
            throw new class ('connection reset') extends RuntimeException implements ClientExceptionInterface {
            };
        };

        $this->expectFailure(fn () => $this->falImage($ws, $http)->generateImage(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('fal-ai/flux-2'),
            ['prompt' => 'A red bicycle', 'images' => [$this->upload('photo.png', $this->png(), 'image/png')]],
        ));

        $this->assertOnlyTheOtherJobIsReserved($ws);
        self::assertCount(1, $this->calls, 'Only the upload was attempted.');
        self::assertStringContainsString('rest.fal.ai/storage/upload', $this->calls[0]);
    }

    public function testFalImageWithABadMediaInputKeepsNothingReserved(): void
    {
        $ws = $this->workspace();

        $this->expectFailure(fn () => $this->falImage($ws, null, 'krea/v2/medium/text-to-image')->generateImage(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('krea/v2/medium/text-to-image'),
            [
                'prompt' => 'A red bicycle',
                'media_style_references' => [$this->upload('a.pdf', '%PDF-1.4', 'application/pdf')],
            ],
        ));

        $this->assertOnlyTheOtherJobIsReserved($ws);
    }

    public function testFalImageWhoseStoredSourceIsNotAnImageKeepsNothingReserved(): void
    {
        $ws = $this->workspace();
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('readStream')->willReturnCallback(static function () {
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, 'plain text, not a picture');
            rewind($stream);

            return $stream;
        });

        $this->expectFailure(fn () => $this->falImage($ws, null, 'fal-ai/flux-2', $cdn)->generateImage(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('fal-ai/flux-2'),
            ['prompt' => 'A red bicycle', 'source_image_object_key' => 'uploads/source.png'],
        ));

        $this->assertOnlyTheOtherJobIsReserved($ws);
    }

    public function testFalImageRefusedByTheProviderIsReleasedOnce(): void
    {
        $ws = $this->workspace();
        $http = $this->falHttp(submitStatus: 500);

        $this->expectFailure(fn () => $this->falImage($ws, $http)->generateImage(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('fal-ai/flux-2'),
            ['prompt' => 'A red bicycle', 'images' => [$this->upload('photo.png', $this->png(), 'image/png')]],
        ));

        // A second release would eat into the other job's reservation.
        $this->assertOnlyTheOtherJobIsReserved($ws);
        self::assertStringContainsString('queue.fal.run/fal-ai/flux-2/edit', end($this->calls));
    }

    public function testFalImageForABringYourOwnKeyWorkspaceNeverTouchesOtherReservations(): void
    {
        $ws = $this->workspace();
        $http = $this->falHttp(submitStatus: 500);

        $this->expectFailure(fn () => $this->falImage($ws, $http, deducts: false)->generateImage(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('fal-ai/flux-2'),
            ['prompt' => 'A red bicycle'],
        ));

        // Nothing was reserved, so nothing may be handed back.
        self::assertEqualsWithDelta(self::OTHER_JOB, (float) $ws->getAllocatedCreditCount()->value, 0.0001);
    }

    public function testFalImageAcceptedByTheProviderStaysReservedOnce(): void
    {
        $ws = $this->workspace();

        $entity = $this->falImage($ws, $this->falHttp())->generateImage(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('fal-ai/flux-2'),
            ['prompt' => 'A red bicycle', 'images' => [$this->upload('photo.png', $this->png(), 'image/png')]],
        );

        self::assertInstanceOf(ImageEntity::class, $entity);
        self::assertSame(State::QUEUED, $entity->getState());
        $reserved = (float) $entity->getMeta('reserved_credit');
        self::assertGreaterThan(0, $reserved);
        self::assertEqualsWithDelta(self::OTHER_JOB + $reserved, (float) $ws->getAllocatedCreditCount()->value, 0.0001);
        self::assertEqualsWithDelta(self::OTHER_JOB + $reserved, end($this->flushed), 0.0001);
        // Charged later, when the result arrives.
        self::assertEqualsWithDelta(100.0, (float) $ws->getCreditCount()->value, 0.0001);
    }

    // ---------------------------------------------------------------- fal video

    public function testFalVideoWithAFrameThatIsNotAnImageKeepsNothingReserved(): void
    {
        $ws = $this->workspace();

        $this->expectFailure(fn () => $this->falVideo($ws)->generateVideo(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('fal-ai/veo3.1/fast'),
            ['prompt' => 'A slow dolly in', 'frames' => [$this->upload('photo.png', 'not an image', 'image/png')]],
        ));

        $this->assertOnlyTheOtherJobIsReserved($ws);
        self::assertSame([], $this->calls);
    }

    public function testFalVideoRefusedByTheProviderIsReleasedOnce(): void
    {
        $ws = $this->workspace();

        $this->expectFailure(fn () => $this->falVideo($ws, $this->falHttp(submitStatus: 500))->generateVideo(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('fal-ai/veo3.1/fast'),
            ['prompt' => 'A slow dolly in'],
        ));

        $this->assertOnlyTheOtherJobIsReserved($ws);
    }

    public function testFalVideoForABringYourOwnKeyWorkspaceNeverTouchesOtherReservations(): void
    {
        $ws = $this->workspace();
        $service = $this->falVideo($ws, $this->falHttp(submitStatus: 500), deducts: false);

        $this->expectFailure(fn () => $service->generateVideo(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('fal-ai/veo3.1/fast'),
            ['prompt' => 'A slow dolly in'],
        ));

        // Nothing was reserved, so nothing may be handed back.
        self::assertSame(['POST https://queue.fal.run/fal-ai/veo3.1/fast'], $this->calls);
        self::assertEqualsWithDelta(self::OTHER_JOB, (float) $ws->getAllocatedCreditCount()->value, 0.0001);
    }

    // ---------------------------------------------------------------- OpenAI

    public function testOpenAiImageWithAFileThatIsNotAnImageKeepsNothingReserved(): void
    {
        $ws = $this->workspace();
        $client = $this->createMock(OpenAiClient::class);
        $client->expects(self::never())->method('sendRequest');
        $registry = $this->registry('openai', ['key' => 'gpt-image-1', 'type' => 'image', 'enabled' => true]);

        $service = new OpenAiImageService(
            $client,
            new CostCalculator($registry, self::RATES),
            $this->createMock(CdnInterface::class),
            new InputMediaStore($this->createMock(CdnInterface::class), new ImageUploadHelper()),
            $registry,
            $this->billing(),
            $this->em($ws),
        );

        $this->expectFailure(fn () => $service->generateImage(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('gpt-image-1'),
            ['prompt' => 'A red bicycle', 'images' => [$this->upload('notes.txt', 'hello', 'text/plain')]],
        ));

        $this->assertReleasedByBilling($ws);
    }

    public function testOpenAiVideoWithAFrameThatIsNotAnImageKeepsNothingReserved(): void
    {
        $ws = $this->workspace();
        $client = $this->createMock(OpenAiClient::class);
        $client->expects(self::never())->method('sendRequest');
        $registry = $this->registry('openai', ['key' => 'sora-2', 'type' => 'video', 'enabled' => true]);

        $service = new OpenAiVideoService(
            $client,
            new CostCalculator($registry, self::RATES),
            $this->createMock(CdnInterface::class),
            new InputMediaStore($this->createMock(CdnInterface::class), new ImageUploadHelper()),
            $registry,
            $this->billing(),
            $this->em($ws),
            new StreamFactory(),
        );

        $this->expectFailure(fn () => $service->generateVideo(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('sora-2'),
            ['prompt' => 'A slow dolly in', 'frames' => [$this->upload('notes.txt', 'hello', 'text/plain')]],
        ));

        $this->assertReleasedByBilling($ws);
    }

    // ---------------------------------------------------------------- Clipdrop

    public function testClipdropWithoutAKeyKeepsNothingReserved(): void
    {
        $ws = $this->workspace();
        $registry = $this->registry('clipdrop', ['key' => 'clipdrop', 'type' => 'image', 'enabled' => true]);

        $service = new ClipdropImageService(
            $this->http(fn () => new JsonResponse([], 500)),
            new RequestFactory(),
            new StreamFactory(),
            new CostCalculator($registry, self::RATES),
            $this->createMock(CdnInterface::class),
            $registry,
            $this->billing(),
            $this->em($ws),
            true,
            true,
            null,
        );

        $this->expectFailure(fn () => $service->generateImage(
            $ws,
            $this->createMock(UserEntity::class),
            new Model('clipdrop'),
            ['prompt' => 'A red bicycle'],
        ));

        $this->assertReleasedByBilling($ws);
        self::assertSame([], $this->calls);
    }

    // ---------------------------------------------------------------- helpers

    private function falImage(
        WorkspaceEntity $ws,
        ?callable $http = null,
        string $model = 'fal-ai/flux-2',
        ?CdnInterface $cdn = null,
        bool $deducts = true,
    ): FalImageService {
        $registry = $this->registry('falai', $this->falCard($model));

        return new FalImageService(
            new FalClient($this->http($http ?? $this->falHttp()), new RequestFactory(), new StreamFactory(), 'fal-key'),
            new Helper('example.test', '1'),
            new CostCalculator($registry, self::RATES),
            $cdn ?? $this->createMock(CdnInterface::class),
            $registry,
            $this->em($ws),
            true,
            true,
            'fal-key',
            $this->billing($deducts),
        );
    }

    private function falVideo(WorkspaceEntity $ws, ?callable $http = null, bool $deducts = true): FalVideoService
    {
        $registry = $this->registry('falai', $this->falCard('fal-ai/veo3.1/fast'));

        return new FalVideoService(
            new FalClient($this->http($http ?? $this->falHttp()), new RequestFactory(), new StreamFactory(), 'fal-key'),
            new Helper('example.test', '1'),
            new CostCalculator($registry, self::RATES),
            $registry,
            $this->createMock(CdnInterface::class),
            $this->em($ws),
            $this->createMock(KlingVoiceService::class),
            $this->billing($deducts),
        );
    }

    /** fal's storage and queue: uploads succeed, the submit answers $submitStatus. */
    private function falHttp(int $submitStatus = 200): callable
    {
        return static function (RequestInterface $request) use ($submitStatus): ResponseInterface {
            $url = (string) $request->getUri();
            if (str_contains($url, 'rest.fal.ai/storage/upload/initiate')) {
                return new JsonResponse([
                    'upload_url' => 'https://storage.googleapis.com/fal/upload-1',
                    'file_url' => 'https://v3.fal.media/files/upload-1.png',
                ]);
            }
            if (str_starts_with($url, 'https://storage.googleapis.com/')) {
                return new JsonResponse([]);
            }
            if ($submitStatus !== 200) {
                return new JsonResponse(['detail' => 'Internal Server Error'], $submitStatus);
            }

            return new JsonResponse([
                'request_id' => 'request-1',
                'response_url' => 'https://queue.fal.run/fal-ai/flux-2/requests/request-1/response',
                'status_url' => 'https://queue.fal.run/fal-ai/flux-2/requests/request-1/status',
            ]);
        };
    }

    private function http(callable $handler): ClientInterface
    {
        $calls = &$this->calls;

        return new class ($handler, $calls) implements ClientInterface {
            /** @var callable */
            private $handler;

            /** @param list<string> $calls */
            public function __construct(callable $handler, private array &$calls)
            {
                $this->handler = $handler;
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->calls[] = $request->getMethod() . ' ' . $request->getUri();

                return ($this->handler)($request);
            }
        };
    }

    private function workspace(): WorkspaceEntity
    {
        $ws = new WorkspaceEntity($this->createMock(UserEntity::class), new Name('Agence'));
        $ws->setCreditCount(new CreditCount(100));
        $ws->allocate(new CreditCount(self::OTHER_JOB));

        return $ws;
    }

    private function billing(bool $deducts = true): BillingService
    {
        $byok = $this->createMock(ByokCreditEligibility::class);
        $byok->method('willDeductCredits')->willReturn($deducts);

        return new BillingService(
            $this->createMock(UsageWindowService::class),
            $byok,
            $this->createMock(EventDispatcherInterface::class),
        );
    }

    /** Records the allocated credits each time the workspace is written. */
    private function em(WorkspaceEntity $ws): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('flush')->willReturnCallback(function () use ($ws): void {
            $this->flushed[] = (float) $ws->getAllocatedCreditCount()->value;
        });

        return $em;
    }

    private function registry(string $service, array $card): ModelRegistry
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturnCallback(
            static fn (mixed $key) => $key === 'directory'
                ? [['key' => $service, 'models' => [$card + ['multiplier' => 5, 'rates' => []]]]]
                : null,
        );
        $registry->method('offsetExists')->willReturnCallback(static fn (mixed $key) => $key === 'directory');

        return $registry;
    }

    private function falCard(string $key): array
    {
        $registry = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        foreach ($registry['directory'] as $service) {
            foreach ($service['key'] === 'falai' ? $service['models'] : [] as $model) {
                if ($model['key'] === $key) {
                    return $model;
                }
            }
        }

        self::fail("fal model {$key} is not in the base registry.");
    }

    private function expectFailure(callable $generate): void
    {
        try {
            $generate();
        } catch (Throwable) {
            return;
        }

        self::fail('The generation was expected to fail.');
    }

    /** Back to what the other job holds, in memory and in what was written last. */
    private function assertOnlyTheOtherJobIsReserved(WorkspaceEntity $ws): void
    {
        self::assertNotSame([], $this->flushed, 'The reservation was written.');
        self::assertGreaterThan(self::OTHER_JOB, max($this->flushed), 'Something was reserved first.');
        self::assertEqualsWithDelta(self::OTHER_JOB, (float) $ws->getAllocatedCreditCount()->value, 0.0001);
        self::assertEqualsWithDelta(
            self::OTHER_JOB,
            end($this->flushed),
            0.0001,
            'The release must be written: an error response discards unflushed changes.',
        );
    }

    /**
     * Reserved, then handed back through BillingService::release, which
     * writes the change itself under the workspace lock in production.
     */
    private function assertReleasedByBilling(WorkspaceEntity $ws): void
    {
        self::assertGreaterThan(self::OTHER_JOB, max($this->flushed ?: [0]), 'Something was reserved first.');
        self::assertEqualsWithDelta(self::OTHER_JOB, (float) $ws->getAllocatedCreditCount()->value, 0.0001);
    }

    private function upload(string $name, string $contents, string $type): UploadedFileInterface
    {
        return new UploadedFile(
            (new StreamFactory())->createStream($contents),
            strlen($contents),
            UPLOAD_ERR_OK,
            $name,
            $type,
        );
    }

    private function png(): string
    {
        $img = imagecreatetruecolor(2, 2);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        ob_start();
        imagepng($img);
        $content = (string) ob_get_clean();
        imagedestroy($img);

        return $content;
    }
}
