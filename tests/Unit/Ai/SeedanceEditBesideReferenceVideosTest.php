<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\GenerateVideoCommandHandler;
use Ai\Application\Services\Titler;
use Ai\Domain\Exceptions\MediaInputExcludedException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\Video\VideoServiceInterface;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalAiClient;
use Ai\Infrastructure\Services\FalAi\Helper;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Ai\Infrastructure\Services\FalAi\VideoService;
use Ai\Infrastructure\Services\InputMediaStore;
use Billing\Domain\Services\BillingService;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Helpers\ImageUploadHelper;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

/**
 * #706: Seedance 2.5 takes its reference videos and its video to edit in one fal field, `video_urls`.
 * fal's documentation describes an edit as modifying "a reference video" and names no way to tell the
 * edited one from extra references, so the card says the video to edit excludes the reference videos:
 * the pair is a 422 before anything reaches fal or is reserved, instead of the reference being uploaded
 * then overwritten, and `@Video1` naming the edited video.
 *
 * The real VideoApi, the real command handler, the real VideoService and the real card of
 * config/registry/base.json; only fal's HTTP client is stubbed.
 */
final class SeedanceEditBesideReferenceVideosTest extends TestCase
{
    private const MODEL = 'bytedance/seedance-2.5';

    /** @var list<string> What was uploaded to fal's storage, by the name the service gave it. */
    private array $uploads = [];

    /** @var list<array{0:string,1:array<string,mixed>}> Endpoint and body of each call to fal. */
    private array $calls = [];

    public function testAVideoToEditWithReferenceVideosIsRefusedBeforeAnyUploadOrReservation(): void
    {
        $workspace = $this->workspace(reserves: false);

        try {
            $this->generate($workspace, [
                'prompt' => 'Make @video1 dance like the reference',
                'media_reference_videos' => [$this->mp4('dance.mp4', 'reference')],
                'media_video' => [$this->mp4('clip.mp4', 'edited')],
            ]);
            self::fail('A video to edit beside reference videos must be refused. Uploaded: '
                . json_encode($this->uploads) . '; sent: ' . json_encode($this->calls, JSON_UNESCAPED_SLASHES));
        } catch (UnprocessableEntityException $error) {
            self::assertSame(422, $error->getCode());
            self::assertSame('media_reference_videos', $error->param);
            self::assertStringContainsString('Vidéos de référence', $error->getMessage());
            self::assertStringContainsString('Vidéo à modifier', $error->getMessage());
        }

        self::assertSame([], $this->uploads, 'nothing goes to fal storage for a refused request');
        self::assertSame([], $this->calls, 'fal is never called');
    }

    public function testALibraryVideoToEditWithReferenceVideosIsRefusedToo(): void
    {
        // The video to edit picked from the Library reaches the service as the source video (27/10).
        $service = $this->service();
        $workspace = $this->workspace(reserves: false);

        $this->expectException(MediaInputExcludedException::class);
        try {
            $service->generateVideo($workspace, $this->user(), new Model(self::MODEL), [
                'prompt' => 'Turn the sky to dusk',
                'source_video_id' => 'generated-video',
                'source_video_url' => 'https://cdn.test/generated.mp4',
                'source_video_target' => 'media:video',
                'media_reference_videos' => [$this->mp4('dance.mp4', 'reference')],
            ]);
        } finally {
            self::assertSame([], $this->uploads);
            self::assertSame([], $this->calls);
        }
    }

    public function testTheCopiesStoredBeforeTheRefusalAreDiscarded(): void
    {
        // The command handler keeps its own copy of each upload before the service runs; a refused
        // request must not leave them behind in the workspace's storage.
        $written = [];
        $deleted = [];
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturnCallback(fn (string $ext) => 'inputs/' . uniqid('', true) . '.' . $ext);
        $cdn->method('getUrl')->willReturnCallback(fn (string $key) => 'https://cdn.test/' . $key);
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $cdn->method('writeStream')->willReturnCallback(function (string $key) use (&$written): void {
            $written[] = $key;
        });
        $cdn->method('delete')->willReturnCallback(function (string $key) use (&$deleted): void {
            $deleted[] = $key;
        });

        try {
            $this->generate($this->workspace(reserves: false), [
                'prompt' => 'Make @video1 dance like the reference',
                'media_reference_videos' => [$this->mp4('dance.mp4', 'reference')],
                'media_video' => [$this->mp4('clip.mp4', 'edited')],
            ], $cdn);
            self::fail('A video to edit beside reference videos must be refused.');
        } catch (UnprocessableEntityException) {
        }

        self::assertCount(2, $written, 'both uploads were stored by the handler');
        self::assertSame($written, $deleted, 'every stored copy is discarded on the refusal');
        self::assertSame([], $this->uploads);
    }

    public function testALibraryReferenceVideoBesideAnUploadedVideoToEditIsRefusedToo(): void
    {
        // An API client chooses where the Library video goes (`source_video_target`): aimed at the
        // reference videos, beside an uploaded video to edit, it would be fetched, then overwritten.
        $service = $this->service();

        $this->expectException(MediaInputExcludedException::class);
        try {
            $service->generateVideo($this->workspace(reserves: false), $this->user(), new Model(self::MODEL), [
                'prompt' => 'Make @video1 dance like the reference',
                'source_video_id' => 'generated-video',
                'source_video_url' => 'https://cdn.test/generated.mp4',
                'source_video_target' => 'media:reference_videos',
                'media_video' => [$this->mp4('clip.mp4', 'edited')],
            ]);
        } finally {
            self::assertSame([], $this->uploads);
            self::assertSame([], $this->calls);
        }
    }

    public function testTheVideoToEditAloneIsSentAsTheOnlyVideoWithTaskEditing(): void
    {
        $this->generate($this->workspace(reserves: true), [
            'prompt' => 'Turn the sky in @video1 to dusk',
            'media_video' => [$this->mp4('clip.mp4', 'edited')],
        ]);

        self::assertSame(['edited'], $this->uploads);
        self::assertCount(1, $this->calls);
        [$endpoint, $body] = $this->calls[0];
        self::assertSame('/bytedance/seedance-2.5/reference-to-video', $endpoint);
        self::assertSame(['https://v3.fal.media/files/edited.mp4'], $body['video_urls']);
        self::assertSame('editing', $body['task']);
        self::assertSame('Turn the sky in @Video1 to dusk', $body['prompt']);
    }

    public function testReferenceVideosAloneAreAllSentWithoutTaskEditing(): void
    {
        $this->generate($this->workspace(reserves: true), [
            'prompt' => 'Dance like @video1 and @video2',
            'media_reference_videos' => [$this->mp4('a.mp4', 'first'), $this->mp4('b.mp4', 'second')],
        ]);

        self::assertSame(['first', 'second'], $this->uploads);
        [$endpoint, $body] = $this->calls[0];
        self::assertSame('/bytedance/seedance-2.5/reference-to-video', $endpoint);
        self::assertSame(
            ['https://v3.fal.media/files/first.mp4', 'https://v3.fal.media/files/second.mp4'],
            $body['video_urls']
        );
        self::assertArrayNotHasKey('task', $body);
    }

    /**
     * Through VideoApi: the handler dispatches to the real command handler, which runs the real service.
     *
     * @param array<string,mixed> $params uploads go in as uploaded files, the rest as the parsed body
     */
    private function generate(WorkspaceEntity $workspace, array $params, ?CdnInterface $storage = null): void
    {
        $user = $this->user();
        $service = $this->service();

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturnCallback(
            fn (string $interface) => $interface === VideoServiceInterface::class
                ? $service
                : throw new \RuntimeException('No titler in this test.')
        );

        $commands = new GenerateVideoCommandHandler(
            new Titler($factory),
            $factory,
            $this->createStub(WorkspaceRepositoryInterface::class),
            $this->createStub(UserRepositoryInterface::class),
            $this->createStub(LibraryItemRepositoryInterface::class),
            $this->createStub(BillingService::class),
            new InputMediaStore($storage ?? $this->createStub(CdnInterface::class), new ImageUploadHelper()),
            new LibraryItemReadPolicy(),
        );

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(fn (object $cmd) => $commands->handle($cmd));

        $api = new VideoApi(
            $this->createStub(Validator::class),
            $dispatcher,
            $this->createStub(LibraryItemRepositoryInterface::class),
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $this->createStub(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(PresetAccessControl::class),
            new PresetRequestComposer(),
        );

        $uploads = array_filter($params, fn ($value) => is_array($value));
        $body = ['model' => self::MODEL] + array_diff_key($params, $uploads);

        $api->handle(
            (new ServerRequest())
                ->withAttribute(WorkspaceEntity::class, $workspace)
                ->withAttribute(UserEntity::class, $user)
                ->withParsedBody($body)
                ->withUploadedFiles($uploads)
        );
    }

    private function service(): VideoService
    {
        $client = $this->createMock(FalAiClient::class);
        $client->method('uploadFileToCdn')->willReturnCallback(function (string $contents): string {
            // Each fixture carries its name at the end of its mdat box.
            $name = substr($contents, 28);
            $this->uploads[] = $name;

            return 'https://v3.fal.media/files/' . $name . '.mp4';
        });
        $client->method('sendRequest')->willReturnCallback(function (string $method, string $endpoint, array $body) {
            $this->calls[] = [$endpoint, $body];
            $response = new Response();
            $response->getBody()->write((string) json_encode([
                'request_id' => 'seedance',
                'response_url' => 'https://queue.fal.run/seedance',
            ]));
            $response->getBody()->rewind();

            return $response;
        });

        $directory = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        )['directory'];
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'directory' ? $directory : null);

        return new VideoService(
            $client,
            new Helper('example.test', '1'),
            new CostCalculator($registry, [self::MODEL => 1]),
            $registry,
            $this->createStub(CdnInterface::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(KlingVoiceService::class),
        );
    }

    /** A refused request reserves nothing; an accepted one reserves once. */
    private function workspace(bool $reserves): WorkspaceEntity&MockObject
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('isModelGranted')->willReturn(true);
        $workspace->method('hasSufficientCredit')->willReturn(true);
        $workspace->expects($reserves ? self::once() : self::never())->method('allocate');

        return $workspace;
    }

    private function user(): UserEntity
    {
        return new UserEntity(new Email('seedance@example.test'), new FirstName('Seedance'), new LastName('Tester'));
    }

    /** A minimal MP4 (ftyp then mdat) whose mdat box ends with $marker, so each upload is told apart. */
    private function mp4(string $filename, string $marker): UploadedFile
    {
        $contents = pack('N', 20) . 'ftypisom' . pack('N', 0) . 'isom'
            . pack('N', 8 + strlen($marker)) . 'mdat' . $marker;

        $stream = (new StreamFactory())->createStream($contents);

        return new UploadedFile($stream, strlen($contents), UPLOAD_ERR_OK, $filename, 'video/mp4');
    }
}
