<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalAiClient;
use Ai\Infrastructure\Services\FalAi\Helper;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Ai\Infrastructure\Services\FalAi\VideoService;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\Validation\Validator;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #705: Seedance 2.5 lost the images given beside a video to edit.
 *
 * The video to edit sends the call to `/reference-to-video`, which reads pictures from
 * `image_urls`. A video taken from the Library (`source_video_id`) did not count as
 * reference media, so one or two plain images were assembled as start/end frames
 * (`image_url`, `end_image_url`…) that this endpoint ignores: a billed generation without
 * the user's images. An uploaded video to edit was already counted.
 *
 * Runs the real `/ai/videos` handler, the real fal video service and the real registry
 * card; only fal's HTTP client and the storage are stubbed.
 */
final class SeedanceImagesBesideEditTest extends TestCase
{
    private const MODEL = 'bytedance/seedance-2.5';
    private const REFERENCE = '/bytedance/seedance-2.5/reference-to-video';
    private const FRAME_FIELDS = ['image_url', 'end_image_url', 'first_frame_url', 'last_frame_url', 'tail_image_url'];
    private const SOURCE_URL = 'https://fal.test/source.mp4';

    /** @return iterable<string,array{0:string,1:int}> */
    public static function videoToEditWithImages(): iterable
    {
        $sources = ['library on the CDN' => 'cdn', 'library elsewhere' => 'external', 'upload' => 'upload'];
        foreach ($sources as $label => $from) {
            yield "$label + 1 image" => [$from, 1];
            yield "$label + 2 images" => [$from, 2];
        }
    }

    /** @dataProvider videoToEditWithImages */
    public function testImagesBesideAVideoToEditGoAsReferences(string $from, int $images): void
    {
        [$endpoint, $body] = $this->send(['prompt' => 'Put her in this scene'], $images, $from);

        self::assertSame(self::REFERENCE, $endpoint);
        self::assertSame('editing', $body['task'] ?? null);
        self::assertSame([match ($from) {
            'upload' => 'https://fal.test/upload.mp4',
            'external' => 'https://library.example.test/source.mp4',
            default => self::SOURCE_URL,
        }], $body['video_urls']);
        $expected = array_map(fn (int $n) => "https://fal.test/image-$n.png", range(1, $images));
        self::assertSame($expected, $body['image_urls'] ?? null);
        foreach (self::FRAME_FIELDS as $field) {
            self::assertArrayNotHasKey($field, $body, "$field is not read by the reference endpoint");
        }
    }

    public function testALibraryVideoAimedAtTheReferenceVideosAlsoTakesTheImagesAsReferences(): void
    {
        [$endpoint, $body] = $this->send(
            ['prompt' => 'She dances like this', 'source_video_target' => 'media:reference_videos'],
            1,
            'cdn',
        );

        self::assertSame(self::REFERENCE, $endpoint);
        self::assertArrayNotHasKey('task', $body);
        self::assertSame([self::SOURCE_URL], $body['video_urls']);
        self::assertSame(['https://fal.test/image-1.png'], $body['image_urls'] ?? null);
        self::assertArrayNotHasKey('image_url', $body);
    }

    public function testWithoutAVideoToEditOneImageStaysTheStartFrame(): void
    {
        [$endpoint, $body] = $this->send(['prompt' => 'She turns around'], 1, null);

        self::assertSame('/bytedance/seedance-2.5/image-to-video', $endpoint);
        self::assertSame('https://fal.test/image-1.png', $body['image_url']);
        self::assertArrayNotHasKey('image_urls', $body);
        self::assertArrayNotHasKey('task', $body);
    }

    public function testWithoutAVideoToEditTwoImagesStayTheStartAndEndFrames(): void
    {
        [$endpoint, $body] = $this->send(['prompt' => 'From day to night'], 2, null);

        self::assertSame('/bytedance/seedance-2.5/image-to-video', $endpoint);
        self::assertSame('https://fal.test/image-1.png', $body['image_url']);
        self::assertSame('https://fal.test/image-2.png', $body['end_image_url']);
        self::assertArrayNotHasKey('image_urls', $body);
        self::assertArrayNotHasKey('task', $body);
    }

    public function testAnEmptyEditTargetLeavesTheFramesAlone(): void
    {
        // The Studio names the target even when no video is chosen: that alone is no reference media.
        $payload = ['prompt' => 'She turns around', 'source_video_target' => 'media:video'];
        [$endpoint, $body] = $this->send($payload, 1, null);

        self::assertSame('/bytedance/seedance-2.5/image-to-video', $endpoint);
        self::assertSame('https://fal.test/image-1.png', $body['image_url']);
        self::assertArrayNotHasKey('image_urls', $body);
    }

    public function testAnApiClientNamingTheBareInputKeyAlsoSendsTheImagesAsReferences(): void
    {
        // The service places the video on `video` as on `media:video`; the deduction must read both alike.
        $payload = ['prompt' => 'Put her in this scene', 'source_video_target' => 'video'];
        [$endpoint, $body] = $this->send($payload, 1, 'cdn');

        self::assertSame(self::REFERENCE, $endpoint);
        self::assertSame([self::SOURCE_URL], $body['video_urls']);
        self::assertSame(['https://fal.test/image-1.png'], $body['image_urls'] ?? null);
        self::assertArrayNotHasKey('image_url', $body);
    }

    public function testASourceVideoWithoutATargetFillsTheVideoToEdit(): void
    {
        // A caller of the service that names no target: the video goes to `media:video`, as the service places it.
        [$endpoint, $body] = $this->send(
            ['prompt' => 'Put her in this scene'],
            1,
            'cdn',
            tweak: function (array $params): array {
                unset($params['source_video_target']);
                return $params;
            },
        );

        self::assertSame(self::REFERENCE, $endpoint);
        self::assertSame('editing', $body['task'] ?? null);
        self::assertSame(['https://fal.test/image-1.png'], $body['image_urls'] ?? null);
        self::assertArrayNotHasKey('image_url', $body);
    }

    public function testKlingV4ALibraryVideoAimedAtTheReferenceVideosTakesTheImagesAsReferences(): void
    {
        [$endpoint, $body] = $this->send(
            ['prompt' => 'She dances like this', 'source_video_target' => 'media:reference_videos'],
            1,
            'cdn',
            'kling/v4',
        );

        self::assertSame('/kling/v4/reference-to-video', $endpoint);
        self::assertSame([self::SOURCE_URL], $body['video_urls']);
        self::assertSame(['https://fal.test/image-1.png'], $body['image_urls'] ?? null);
        self::assertArrayNotHasKey('start_image_url', $body);
    }

    public function testAVideoAimedAtAnInputTheModelLacksDoesNotTurnTheFramesIntoReferences(): void
    {
        // Kling v4 has no video to edit: aimed at `media:video` (the API's default), the video fills
        // nothing on its reference endpoint, so the images it was given stay start and end frames.
        [$endpoint, $body] = $this->send(['prompt' => 'From day to night'], 2, 'cdn', 'kling/v4');

        self::assertSame('https://fal.test/image-1.png', $body['start_image_url'] ?? null);
        self::assertSame('https://fal.test/image-2.png', $body['end_image_url'] ?? null);
        self::assertArrayNotHasKey('image_urls', $body);
        self::assertNotSame('/kling/v4/reference-to-video', $endpoint);
    }

    /**
     * Posts to `/ai/videos` and returns what reached fal.
     *
     * @param 'cdn'|'external'|'upload'|null $video where the video to edit comes from, null for none
     * @param null|callable(array<string,mixed>):array<string,mixed> $tweak what a caller other than the API changes
     * @return array{0:string,1:array<string,mixed>}
     */
    private function send(
        array $payload,
        int $images,
        ?string $video,
        string $model = self::MODEL,
        ?callable $tweak = null,
    ): array
    {
        $user = new UserEntity(new Email('seedance-705@example.test'), new FirstName('Seed'), new LastName('Ance'));
        $workspace = $user->getCurrentWorkspace();

        $library = new VideoEntity($workspace, $user, new Model('fal-ai/video'));
        $library->setOutputFile(new FileEntity(
            new Storage($video === 'external' ? 'external' : 'cdn'),
            new ObjectKey('ws/u/source.mp4'),
            new Url('https://library.example.test/source.mp4'),
            new Size(10),
        ));
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->method('ofId')->willReturn($library);

        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('getAdapterLookupKey')->willReturn('cdn');
        $cdn->method('getTemporaryUrl')->willReturnCallback(fn (string $key) => 'https://library.example.test/' . $key);
        $cdn->method('readStream')->willReturnCallback(function () {
            $stream = fopen('php://memory', 'r+b');
            fwrite($stream, $this->mp4());
            rewind($stream);
            return $stream;
        });

        $sent = [];
        $imageCount = 0;
        $client = $this->createMock(FalAiClient::class);
        $client->method('uploadFileToCdn')->willReturnCallback(
            function (string $contents, string $filename, string $type) use (&$imageCount): string {
                if (str_starts_with($filename, 'provider-source-video')) {
                    return self::SOURCE_URL;
                }
                if (str_starts_with($type, 'video/')) {
                    return 'https://fal.test/upload.mp4';
                }
                return 'https://fal.test/image-' . (++$imageCount) . '.png';
            }
        );
        $client->method('queuePath')->willReturnArgument(0);
        $client->expects(self::once())->method('sendRequest')->willReturnCallback(
            function (string $method, string $endpoint, array $body) use (&$sent): Response {
                $sent = [$endpoint, $body];
                $response = new Response();
                $response->getBody()->write('{"request_id":"r-705","response_url":"https://queue.fal.run/r-705"}');
                $response->getBody()->rewind();
                return $response;
            }
        );

        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([
            ['key' => 'falai', 'models' => [$this->card($model)]],
        ]);
        $calc = $this->createMock(CostCalculator::class);
        $calc->method('estimate')->willReturn(new CreditCount(1));

        $service = new VideoService(
            $client,
            new Helper('example.test', '1'),
            $calc,
            $registry,
            $cdn,
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(KlingVoiceService::class),
            $this->createMock(BillingService::class),
        );

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->willReturnCallback(
            fn (GenerateVideoCommand $cmd) => $service->generateVideo(
                $cmd->workspace,
                $cmd->user,
                $cmd->model,
                $tweak ? $tweak($cmd->params) : $cmd->params,
            )
        );

        $uploads = ['frames' => array_map(fn () => $this->png(), range(1, $images))];
        $payload += ['model' => $model];
        if ($video === 'upload') {
            $uploads['media_video'] = [$this->upload($this->mp4(), 'edit.mp4', 'video/mp4')];
        } elseif ($video !== null) {
            $payload['source_video_id'] = (string) $library->getId();
        }

        $validator = $this->createMock(Validator::class);
        $handler = new VideoApi(
            $validator,
            $dispatcher,
            $repository,
            $cdn,
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $this->createMock(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(\Presentation\AccessControls\PresetAccessControl::class),
            $this->createStub(\Preset\Application\Services\PresetRequestComposer::class),
        );

        $handler->handle(
            (new ServerRequest())
                ->withAttribute(UserEntity::class, $user)
                ->withAttribute(WorkspaceEntity::class, $workspace)
                ->withUploadedFiles($uploads)
                ->withParsedBody($payload)
        );

        return $sent;
    }

    private function card(string $key): array
    {
        $registry = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        foreach ($registry['directory'] as $service) {
            foreach (($service['key'] ?? null) === 'falai' ? $service['models'] : [] as $model) {
                if (($model['key'] ?? null) === $key) {
                    return $model;
                }
            }
        }

        self::fail("The $key card is missing from the registry.");
    }

    private function upload(string $contents, string $name, string $type): UploadedFileInterface
    {
        $stream = (new StreamFactory())->createStream($contents);

        return new UploadedFile($stream, strlen($contents), UPLOAD_ERR_OK, $name, $type);
    }

    private function png(): UploadedFileInterface
    {
        $image = imagecreatetruecolor(1, 1);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagepng($image);
        $contents = (string) ob_get_clean();
        imagedestroy($image);

        return $this->upload($contents, 'frame.png', 'image/png');
    }

    private function mp4(): string
    {
        return pack('N', 20) . 'ftypisom' . pack('N', 0) . 'isom' . pack('N', 8) . 'mdat';
    }
}
