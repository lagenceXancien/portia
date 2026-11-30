<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\InvalidFrameRolesException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalAiClient;
use Ai\Infrastructure\Services\FalAi\Helper;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Ai\Infrastructure\Services\FalAi\VideoService;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\FileService;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #443, independent check: the roles of POST /videos follow the final order of the images (library
 * frames placed by `frame_library_item_positions` among the uploads), from the real VideoApi to the
 * real VideoService on the real Seedance 2.5 card. Only fal's HTTP client is a double; the command
 * reaches the service as GenerateVideoCommandHandler hands it over.
 */
final class VideoImageRolesOrderTest extends TestCase
{
    private const MODEL = 'bytedance/seedance-2.5';
    private const IMAGE_TO_VIDEO = '/bytedance/seedance-2.5/image-to-video';
    private const REFERENCE_TO_VIDEO = '/bytedance/seedance-2.5/reference-to-video';

    /** @var array{0:string,1:array<string,mixed>}|null */
    private ?array $sent = null;

    public function testTheRolesFollowTheFinalOrderWhenALibraryFrameIsPlacedAfterAnUpload(): void
    {
        $upload = $this->png(2);
        $library = $this->png(1);

        // Final order: the upload first, the library image second (position 1).
        $this->post(['frame_library_item_positions' => [1], 'frame_roles' => ['start', 'end']], $library, [$upload]);
        self::assertSame(self::IMAGE_TO_VIDEO, $this->sent[0]);
        self::assertSame($this->url($upload), $this->sent[1]['image_url']);
        self::assertSame($this->url($library), $this->sent[1]['end_image_url']);

        $this->post(['frame_library_item_positions' => [1], 'frame_roles' => ['end', 'start']], $library, [$upload]);
        self::assertSame($this->url($library), $this->sent[1]['image_url']);
        self::assertSame($this->url($upload), $this->sent[1]['end_image_url']);
    }

    public function testAStartImageNextToAReferenceVideoIsRefusedThroughTheApiWithNothingHeld(): void
    {
        $user = $this->user();
        $workspace = $user->getCurrentWorkspace();

        try {
            $this->post(['frame_roles' => ['start']], null, [$this->png(2)], $user, ['media_reference_videos' => [$this->mp4()]]);
            self::fail('A start image next to a reference video must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('frame_roles', $error->param);
            self::assertStringContainsString('reference videos or sounds', $error->getMessage());
        }

        self::assertNull($this->sent, 'Nothing may reach fal.');
        self::assertEquals(0, (float) $workspace->getAllocatedCreditCount()->value, 'Nothing may stay reserved.');
    }

    public function testUploadedFramesAreReorderedByTheRoles(): void
    {
        $first = $this->png(1);
        $second = $this->png(2);
        $this->service()->generateVideo($this->user()->getCurrentWorkspace(), $this->user(), new Model(self::MODEL), [
            'prompt' => 'A slow dolly in',
            'frames' => [$this->upload($first), $this->upload($second)],
            'frame_roles' => ['end', 'start'],
        ]);

        self::assertSame(self::IMAGE_TO_VIDEO, $this->sent[0]);
        self::assertSame($this->url($second), $this->sent[1]['image_url']);
        self::assertSame($this->url($first), $this->sent[1]['end_image_url']);
    }

    public function testTheServiceReadsARoleWhateverItsCaseAndSpaces(): void
    {
        // Callers other than VideoApi (Visual Studio, remix) reach the service directly.
        $video = $this->generate(['frame_urls' => ['https://cdn.test/a.png'], 'frame_roles' => [' Reference ']]);

        self::assertSame(self::REFERENCE_TO_VIDEO, $this->sent[0]);
        self::assertSame(['https://cdn.test/a.png'], $this->sent[1]['image_urls']);
        self::assertSame(['reference'], $video->getMeta('frame_path')['roles']);
    }

    public function testARoleTheCardDoesNotListIsRefusedEvenIfAnotherCardTakesIt(): void
    {
        $directory = $this->directory(function (array &$frames): void {
            $frames['roles'] = ['reference'];
        });

        try {
            $this->generate(['frame_urls' => ['https://cdn.test/a.png'], 'frame_roles' => ['start']], $directory);
            self::fail('start is not one of this card\'s roles.');
        } catch (InvalidFrameRolesException $error) {
            self::assertSame(InvalidFrameRolesException::UNKNOWN_ROLE, $error->reason);
            self::assertSame(['reference'], $error->allowed);
        }
        self::assertNull($this->sent);
    }

    public function testACardThatDoesNotExcludeMediaKeepsTheStartImageWithAReferenceVideo(): void
    {
        $directory = $this->directory(function (array &$frames): void {
            $frames['roles_exclusive'] = false;
        });

        $this->generate([
            'frame_urls' => ['https://cdn.test/a.png'],
            'frame_roles' => ['start'],
            'media_reference_videos' => [$this->mp4()],
        ], $directory);

        self::assertNotNull($this->sent, 'Only roles_exclusive refuses a start image next to a video.');
    }

    public function testASinglePictureIsRecordedAsTheDeducedStartFrame(): void
    {
        $video = $this->generate(['frame_urls' => ['https://cdn.test/a.png']]);

        self::assertEquals(
            ['endpoint' => self::IMAGE_TO_VIDEO, 'source' => 'deduced', 'roles' => ['start']],
            $video->getMeta('frame_path'),
        );
    }

    public function testMalformedRolesAreRefusedByTheApiBeforeTheService(): void
    {
        foreach (
            [
            'nested lists' => [['start'], ['end']],
            'a very long list' => array_fill(0, 500, 'reference'),
            'a scalar for two images' => 'start',
            ] as $name => $roles
        ) {
            $this->sent = null;
            try {
                $this->post(['frame_roles' => $roles], null, [$this->png(1), $this->png(2)]);
                self::fail($name . ' must be refused.');
            } catch (UnprocessableEntityException $error) {
                self::assertSame('frame_roles', $error->param, $name);
            }
            self::assertNull($this->sent, $name);
        }
    }

    /**
     * POST /videos through the real VideoApi; the dispatched command runs on the real VideoService.
     *
     * @param list<UploadedFile> $uploads
     */
    private function post(array $payload, ?string $library, array $uploads, ?UserEntity $user = null, array $files = []): VideoEntity
    {
        $this->sent = null;
        $user ??= $this->user();
        $service = $this->service();

        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $fileService = $this->createMock(FileService::class);
        if ($library !== null) {
            $image = $this->libraryImage($user);
            $repository->method('ofId')->willReturn($image);
            $fileService->method('getFileContents')->willReturn($library);
            $payload['frame_library_item_ids'] = [(string) $image->getId()];
        }

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static fn (GenerateVideoCommand $cmd) => $service->generateVideo($cmd->workspace, $cmd->user, $cmd->model, $cmd->params)
        );

        $validator = $this->createMock(Validator::class);
        $handler = new VideoApi(
            $validator,
            $dispatcher,
            $repository,
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $fileService,
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(\Presentation\AccessControls\PresetAccessControl::class),
            $this->createStub(\Preset\Application\Services\PresetRequestComposer::class),
        );

        $request = (new ServerRequest())
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute(WorkspaceEntity::class, $user->getCurrentWorkspace())
            ->withUploadedFiles(array_filter(['frames' => array_map(fn (string $png) => $this->upload($png), $uploads)]) + $files)
            ->withParsedBody(['model' => self::MODEL, 'prompt' => 'A slow dolly in'] + $payload);

        $handler->handle($request);

        return new VideoEntity($user->getCurrentWorkspace(), $user, new Model(self::MODEL));
    }

    private function generate(array $params, ?array $directory = null): VideoEntity
    {
        $this->sent = null;
        $user = $this->user();

        return $this->service($directory)->generateVideo($user->getCurrentWorkspace(), $user, new Model(self::MODEL), $params + ['prompt' => 'A slow dolly in']);
    }

    private function service(?array $directory = null): VideoService
    {
        $client = $this->createMock(FalAiClient::class);
        $client->method('uploadFileToCdn')->willReturnCallback(fn (string $contents) => 'https://cdn.test/' . md5($contents));
        $client->method('sendRequest')->willReturnCallback(function (string $method, string $endpoint, array $body): Response {
            $this->sent = [$endpoint, $body];
            $response = new Response();
            $response->getBody()->write('{"request_id":"r1","response_url":"https://queue.fal.run/r1"}');
            $response->getBody()->rewind();

            return $response;
        });

        $directory ??= $this->directory();
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturnCallback(fn ($key) => $key === 'directory' ? $directory : null);

        return new VideoService(
            $client,
            new Helper('example.test', '1'),
            new CostCalculator($registry, [self::MODEL => 23.54]),
            $registry,
            $this->createMock(CdnInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(KlingVoiceService::class),
        );
    }

    /** The real registry, the Seedance 2.5 card's frames optionally changed. */
    private function directory(?callable $frames = null): array
    {
        $directory = json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        )['directory'];
        if ($frames !== null) {
            foreach ($directory as &$service) {
                foreach ($service['models'] as &$model) {
                    if ($model['key'] === self::MODEL) {
                        $frames($model['config']['frames']);
                    }
                }
            }
            unset($service, $model);
        }

        return $directory;
    }

    private function url(string $png): string
    {
        return 'https://cdn.test/' . md5($png);
    }

    private function png(int $width): string
    {
        $image = imagecreatetruecolor($width, 1);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function upload(string $png): UploadedFile
    {
        return new UploadedFile((new StreamFactory())->createStream($png), strlen($png), UPLOAD_ERR_OK, 'frame.png', 'image/png');
    }

    private function mp4(): UploadedFile
    {
        $bytes = pack('N', 20) . 'ftyp' . 'isom' . pack('N', 0) . 'isom' . pack('N', 8) . 'mdat';

        return new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'dance.mp4', 'video/mp4');
    }

    private function libraryImage(UserEntity $user): ImageEntity
    {
        $image = new ImageEntity($user->getCurrentWorkspace(), $user, new Model('fal-ai/image'));
        $image->setOutputFile(new ImageFileEntity(
            new Storage('local'),
            new ObjectKey('frames/library.png'),
            new Url('https://example.test/frames/library.png'),
            new Size(1024),
            new Width(1),
            new Height(1),
            new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        ));

        return $image;
    }

    private function user(): UserEntity
    {
        $user = new UserEntity(new Email('roles-order@example.test'), new FirstName('Roles'), new LastName('Order'));
        $user->getCurrentWorkspace()->setCreditCount(new \Billing\Domain\ValueObjects\CreditCount(100000));

        return $user;
    }
}
