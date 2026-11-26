<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\GenerateImageCommandHandler;
use Ai\Application\CommandHandlers\GenerateVideoCommandHandler;
use Ai\Application\Commands\GenerateImageCommand;
use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\Titler;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\CompositionDetails;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Domain\ValueObjects\Visibility;
use Ai\Infrastructure\Services\InputMediaStore;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Ai\ImagesApi;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\RequestHandlers\Api\Editor\CreateEditorDocumentFromMessageRequestHandler;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Helpers\ImageUploadHelper;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

final class LibrarySourceAuthorizationTest extends TestCase
{
    public function testImageHandlerRejectsColleaguePrivateSourceBeforeDispatchOrFileRead(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new ImageEntity(
            $workspace,
            $owner,
            new Model('source-image'),
            visibility: Visibility::PRIVATE,
        );

        $repo = $this->repositoryReturning($source);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('getAdapterLookupKey');
        $cdn->expects(self::never())->method('getUrl');

        $handler = new ImagesApi(
            $this->validator(),
            $dispatcher,
            $repo,
            $cdn,
            $this->accessControl(),
            $this->createStub(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(PresetAccessControl::class),
            $this->createStub(PresetRequestComposer::class),
        );

        $error = $this->captureNotFound(fn() => $handler->handle(
            $this->request($workspace, $colleague, [
                'model' => 'target-image',
                'source_image_id' => (string) $source->getId(),
            ])
        ));

        self::assertSame('source_image_id', $error->param);
        self::assertSame('resource_not_found', $error->errorCode);
    }

    public function testImageHandlerRejectsColleaguePrivateListedReferenceBeforeFileRead(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new ImageEntity(
            $workspace,
            $owner,
            new Model('source-image'),
            visibility: Visibility::PRIVATE,
        );

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $files = $this->createMock(FileService::class);
        $files->expects(self::never())->method('getFileContents');

        $handler = new ImagesApi(
            $this->validator(),
            $dispatcher,
            $this->repositoryReturning($source),
            $this->createStub(CdnInterface::class),
            $this->accessControl(),
            $files,
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(PresetAccessControl::class),
            $this->createStub(PresetRequestComposer::class),
        );

        $error = $this->captureNotFound(fn() => $handler->handle(
            $this->request($workspace, $colleague, [
                'model' => 'target-image',
                'source_image_ids' => [(string) $source->getId()],
                'source_image_targets' => ['media:model_image'],
            ])
        ));

        self::assertSame('source_image_ids', $error->param);
        self::assertSame('resource_not_found', $error->errorCode);
    }

    public function testVideoHandlerRejectsColleaguePrivateVideoBeforeDispatchOrFileRead(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new VideoEntity(
            $workspace,
            $owner,
            new Model('source-video'),
            visibility: Visibility::PRIVATE,
        );

        $this->assertVideoBoundaryRejects(
            $source,
            'source_video_id',
            $workspace,
            $colleague
        );
    }

    public function testVideoHandlerRejectsColleaguePrivateAudioBeforeDispatchOrFileRead(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = $this->composition($workspace, $owner);

        $this->assertVideoBoundaryRejects(
            $source,
            'source_audio_id',
            $workspace,
            $colleague
        );
    }

    public function testVideoHandlerRejectsColleaguePrivateFrameBeforeDispatchOrFileRead(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new ImageEntity(
            $workspace,
            $owner,
            new Model('source-frame'),
            visibility: Visibility::PRIVATE,
        );

        $this->assertVideoBoundaryRejects(
            $source,
            'frame_library_item_ids',
            $workspace,
            $colleague
        );
    }

    public function testImageCommandRejectsPrivateSourceBeforeBillingProviderOrPersistence(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new ImageEntity(
            $workspace,
            $owner,
            new Model('source-image'),
            visibility: Visibility::PRIVATE,
        );

        $repo = $this->repositoryReturning($source, expectNoAdd: true);
        $factory = $this->providerFactoryWithNoCalls();
        $billing = $this->billingWithNoCalls();

        $handler = new GenerateImageCommandHandler(
            new Titler($factory),
            $factory,
            $this->createStub(WorkspaceRepositoryInterface::class),
            $this->createStub(UserRepositoryInterface::class),
            $repo,
            $billing,
            $this->inputsWithNoWrites(),
            new LibraryItemReadPolicy(),
        );

        $command = new GenerateImageCommand($workspace, $colleague, 'target-image');
        $command->param('source_image_id', (string) $source->getId());

        $this->expectException(LibraryItemNotFoundException::class);
        $handler->handle($command);
    }

    public function testImageCommandRejectsPrivateListedSourceBeforeBillingProviderOrPersistence(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new ImageEntity(
            $workspace,
            $owner,
            new Model('source-image'),
            visibility: Visibility::PRIVATE,
        );

        $factory = $this->providerFactoryWithNoCalls();
        $handler = new GenerateImageCommandHandler(
            new Titler($factory),
            $factory,
            $this->createStub(WorkspaceRepositoryInterface::class),
            $this->createStub(UserRepositoryInterface::class),
            $this->repositoryReturning($source, expectNoAdd: true),
            $this->billingWithNoCalls(),
            $this->inputsWithNoWrites(),
            new LibraryItemReadPolicy(),
        );

        $command = new GenerateImageCommand($workspace, $colleague, 'target-image');
        $command->param('source_image_ids', [(string) $source->getId()]);

        $this->expectException(LibraryItemNotFoundException::class);
        $handler->handle($command);
    }

    public function testVideoCommandRejectsPrivateVideoBeforeBillingProviderOrPersistence(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $source = new VideoEntity(
            $workspace,
            $owner,
            new Model('source-video'),
            visibility: Visibility::PRIVATE,
        );

        $this->assertVideoCommandRejects(
            $source,
            'source_video_id',
            $workspace,
            $colleague
        );
    }

    public function testVideoCommandRejectsPrivateAudioBeforeBillingProviderOrPersistence(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();

        $this->assertVideoCommandRejects(
            $this->composition($workspace, $owner),
            'source_audio_id',
            $workspace,
            $colleague
        );
    }

    public function testVideoCommandRejectsPrivateFrameBeforeBillingProviderOrPersistence(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();

        $this->assertVideoCommandRejects(
            new ImageEntity(
                $workspace,
                $owner,
                new Model('source-frame'),
                visibility: Visibility::PRIVATE,
            ),
            'frame_library_item_ids',
            $workspace,
            $colleague
        );
    }

    public function testMessageTransformationRejectsColleaguePrivateConversationBeforeSideEffects(): void
    {
        [$owner, $colleague, $workspace] = $this->sharedActors();
        $conversation = new ConversationEntity($workspace, $owner);
        $conversation->setVisibility(Visibility::PRIVATE);
        $parent = MessageEntity::userMessage(
            $conversation,
            new Content('Question'),
            $owner,
            new Model('chat-model'),
            new CreditCount(0)
        );
        $message = MessageEntity::assistantMessage(
            $conversation,
            new Content('Private answer'),
            $parent,
            new CreditCount(0),
            new Model('chat-model')
        );

        $documents = $this->createMock(LibraryItemRepositoryInterface::class);
        $documents->expects(self::never())->method('ofExternalId');
        $documents->expects(self::never())->method('add');

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('find')->willReturn($message);
        $em->expects(self::never())->method('flush');

        $handler = new CreateEditorDocumentFromMessageRequestHandler(
            $this->validator(),
            $documents,
            $em,
            $this->accessControl(),
            new LibraryItemReadPolicy(),
            new EditorDocumentFormatter()
        );

        $error = $this->captureNotFound(fn() => $handler->handle(
            $this->request($workspace, $colleague, [
                'message_id' => (string) $message->getId(),
            ])
        ));

        self::assertSame('message_id', $error->param);
        self::assertSame('resource_not_found', $error->errorCode);
    }

    public function testSelectedOutputIsResolvedOnlyInsideTheAuthorizedGeneration(): void
    {
        [$owner, , $workspace] = $this->sharedActors();
        $source = new ImageEntity($workspace, $owner, new Model('source-image'));
        for ($i = 0; $i < 2; $i++) {
            $file = new \File\Domain\Entities\ImageFileEntity(
                new Storage('external'), new ObjectKey("$i.png"), new Url("https://cdn.test/$i.png"),
                new Size(100), new \File\Domain\ValueObjects\Width(1), new \File\Domain\ValueObjects\Height(1),
                new \File\Domain\ValueObjects\BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
            );
            $source->addOutputFile($file);
        }
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo->method('ofId')->willReturn($source);
        $handler = new ImagesApi(
            $this->createStub(Validator::class), $this->createMock(Dispatcher::class), $repo,
            $cdn, $this->accessControl(), $this->createStub(FileService::class), new StreamFactory(),
            new UploadedFileFactory(), $this->createStub(PresetAccessControl::class), $this->createStub(PresetRequestComposer::class),
        );
        $method = new \ReflectionMethod($handler, 'resolveSourceImage');
        $method->setAccessible(true);
        $cmd = new GenerateImageCommand($workspace, $owner, 'test');
        $payload = (object) ['source_image_id' => (string) $source->getId(), 'source_image_file_id' => (string) $file->getId()];
        $method->invoke($handler, $cmd, $payload, $workspace, $owner);
        self::assertSame('https://cdn.test/1.png', $cmd->params['source_image_url']);
        $payload->source_image_file_id = (string) new \Shared\Domain\ValueObjects\Id();
        $this->expectException(NotFoundException::class);
        $method->invoke($handler, $cmd, $payload, $workspace, $owner);
    }

    /**
     * R-A1: a forged object key with no id would make fal read another
     * workspace's file. Only resolveSourceImage() may write it.
     */
    public function testImageHandlerDropsClientSuppliedSourceObjectKey(): void
    {
        [, $colleague, $workspace] = $this->sharedActors();
        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo->expects(self::never())->method('ofId');

        $cmd = $this->dispatchImage($repo, $this->request($workspace, $colleague, [
            'model' => 'target-image',
            'prompt' => 'a red bicycle',
            'source_image_target' => 'images',
            ...self::forged('image'),
        ])->withUploadedFiles([
            'source_image_object_key' => $this->upload('x.png', 'image/png'),
        ]));

        self::assertSame('a red bicycle', $cmd->params['prompt']);
        self::assertSame('images', $cmd->params['source_image_target']);
        self::assertSame([], array_intersect_key($cmd->params, self::forged('image')));
    }

    /** An id still resolves, and the file it names wins over a forged key. */
    public function testImageHandlerResolvesTheIdAndIgnoresAForgedKeyBesideIt(): void
    {
        [$owner, , $workspace] = $this->sharedActors();
        $source = new ImageEntity($workspace, $owner, new Model('source-image'));
        $source->setOutputFile(new \File\Domain\Entities\ImageFileEntity(
            new Storage('external'), new ObjectKey('ws-a/u/mine.png'), new Url('https://cdn.test/mine.png'),
            new Size(100), new \File\Domain\ValueObjects\Width(1), new \File\Domain\ValueObjects\Height(1),
            new \File\Domain\ValueObjects\BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        ));

        $cmd = $this->dispatchImage($this->repositoryReturning($source), $this->request($workspace, $owner, [
            'model' => 'target-image',
            'source_image_id' => (string) $source->getId(),
            'source_image_target' => 'media:image_url',
            ...self::forged('image'),
        ]));

        self::assertSame((string) $source->getId(), $cmd->params['source_image_id']);
        self::assertSame('https://cdn.test/mine.png', $cmd->params['source_image_url']);
        self::assertSame('media:image_url', $cmd->params['source_image_target']);
        self::assertArrayNotHasKey('source_image_object_key', $cmd->params);
        self::assertArrayNotHasKey('source_image_filename', $cmd->params);
        self::assertArrayNotHasKey('source_image_content_type', $cmd->params);
    }

    /** A locked preset pins model settings, never a source file. */
    public function testImageHandlerDropsASourceKeyPinnedByAPreset(): void
    {
        [, $colleague, $workspace] = $this->sharedActors();
        $preset = (new \Preset\Domain\Entities\PresetEntity(
            \Preset\Domain\ValueObjects\Type::IMAGE_GENERATION,
            new \Preset\Domain\ValueObjects\Title('Pinned source')
        ))
            ->setModel(new Model('target-image'))
            ->setTemplate(new \Preset\Domain\ValueObjects\Template('a poster'))
            ->setSettings(new \Preset\Domain\ValueObjects\Settings(['params' => [
                'strength' => '0.4',
                'source_image_object_key' => 'ws-b/u/x.png',
                'source_image_url' => 'https://cdn.test/ws-b/u/x.png',
            ]]))
            ->setLocked(true);
        $presets = $this->createStub(PresetAccessControl::class);
        $presets->method('denyUnlessPlanGrants')->willReturn($preset);

        $cmd = $this->dispatchImage(
            $this->createStub(LibraryItemRepositoryInterface::class),
            $this->request($workspace, $colleague, ['preset' => (string) $preset->getId()]),
            $presets,
        );

        self::assertSame('0.4', $cmd->params['strength']);
        self::assertArrayNotHasKey('source_image_object_key', $cmd->params);
        self::assertArrayNotHasKey('source_image_url', $cmd->params);
    }

    public function testVideoHandlerDropsClientSuppliedVideoAndAudioKeys(): void
    {
        [, $colleague, $workspace] = $this->sharedActors();
        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo->expects(self::never())->method('ofId');
        $forged = self::forged('video') + self::forged('audio');

        $cmd = $this->dispatchVideo($repo, $this->request($workspace, $colleague, [
            'model' => 'target-video',
            'duration' => '5',
            'source_video_target' => 'media:video',
            'source_audio_target' => 'media:audio',
            ...$forged,
        ])->withUploadedFiles([
            'source_video_object_key' => $this->upload('x.mp4', 'video/mp4'),
        ]));

        self::assertSame('5', $cmd->params['duration']);
        self::assertSame('media:video', $cmd->params['source_video_target']);
        self::assertSame('media:audio', $cmd->params['source_audio_target']);
        self::assertSame([], array_intersect_key($cmd->params, $forged));
    }

    public function testVideoHandlerResolvesVideoAndAudioIdsAndIgnoresForgedKeysBesideThem(): void
    {
        [$owner, , $workspace] = $this->sharedActors();
        $video = new VideoEntity($workspace, $owner, new Model('source-video'));
        $video->setOutputFile(new FileEntity(
            new Storage('external'), new ObjectKey('ws-a/u/mine.mp4'), new Url('https://cdn.test/mine.mp4'), new Size(10)
        ));
        $audio = new CompositionEntity(
            $workspace, $owner, new Model('source-audio'), new Title('Mine'), new CompositionDetails(),
            new FileEntity(new Storage('external'), new ObjectKey('ws-a/u/mine.mp3'), new Url('https://cdn.test/mine.mp3'), new Size(10)),
        );
        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo->method('ofId')->willReturnCallback(
            fn($id) => (string) $id === (string) $video->getId() ? $video : $audio
        );

        $cmd = $this->dispatchVideo($repo, $this->request($workspace, $owner, [
            'model' => 'target-video',
            'source_video_id' => (string) $video->getId(),
            'source_audio_id' => (string) $audio->getId(),
            ...self::forged('video'),
            ...self::forged('audio'),
        ]));

        self::assertSame('https://cdn.test/mine.mp4', $cmd->params['source_video_url']);
        self::assertSame('https://cdn.test/mine.mp3', $cmd->params['source_audio_url']);
        self::assertSame('media:video', $cmd->params['source_video_target']);
        self::assertSame('media:audio', $cmd->params['source_audio_target']);
        foreach (['video', 'audio'] as $kind) {
            foreach (['object_key', 'filename', 'content_type'] as $suffix) {
                self::assertArrayNotHasKey("source_{$kind}_{$suffix}", $cmd->params);
            }
        }
    }

    /**
     * R-A1, both endpoints, every source kind, as a file reference and as a
     * URL (and with the casing and brackets a form client might use): none of
     * it reaches the command.
     *
     * @return iterable<string,array{string,string,string}>
     */
    public static function forgedSourceKeys(): iterable
    {
        foreach (['image', 'video'] as $endpoint) {
            foreach (['image', 'video', 'audio'] as $kind) {
                foreach (['object_key', 'url', 'filename', 'content_type'] as $suffix) {
                    yield "$endpoint endpoint, $kind $suffix" => [$endpoint, "source_{$kind}_{$suffix}", "x-$kind"];
                }
            }
        }
        yield 'image endpoint, url list' => ['image', 'source_image_url[]', 'x'];
        yield 'image endpoint, mixed case' => ['image', 'Source_Image_Object_Key', 'x'];
        yield 'video endpoint, padded' => ['video', ' source_video_url', 'x'];
        yield 'video endpoint, unknown source key' => ['video', 'source_audio_path', 'x'];
    }

    /** @dataProvider forgedSourceKeys */
    public function testNoEndpointLetsAClientWriteAServerOnlySourceKey(string $endpoint, string $key, string $value): void
    {
        [, $colleague, $workspace] = $this->sharedActors();
        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo->expects(self::never())->method('ofId');
        $request = $this->request($workspace, $colleague, [
            'model' => 'target-' . $endpoint, 'prompt' => 'p', $key => $value,
        ]);

        $cmd = $endpoint === 'image' ? $this->dispatchImage($repo, $request) : $this->dispatchVideo($repo, $request);

        self::assertSame('p', $cmd->params['prompt']);
        foreach (array_keys($cmd->params) as $sent) {
            self::assertFalse(
                \Ai\Domain\Services\SourceParamPolicy::isServerOnly($sent),
                "server-only key `$sent` reached the command"
            );
            self::assertStringStartsNotWith('source_', strtolower(trim((string) $sent)));
        }
    }

    /**
     * Handler to provider service: what the request handler hands the command
     * is what the fal services read. With a forged key and URL the storage is
     * never read and no URL is forwarded; the same params unfiltered would
     * have been (control).
     */
    public function testForgedSourceNeverReachesTheProviderServices(): void
    {
        [, $colleague, $workspace] = $this->sharedActors();
        $forged = self::forged('image') + self::forged('video') + self::forged('audio');
        $repo = $this->createStub(LibraryItemRepositoryInterface::class);

        $image = $this->dispatchImage($repo, $this->request($workspace, $colleague, ['model' => 'target-image'] + $forged));
        $video = $this->dispatchVideo($repo, $this->request($workspace, $colleague, ['model' => 'target-video'] + $forged));

        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method(self::anything());
        $images = (new \ReflectionClass(\Ai\Infrastructure\Services\FalAi\ImageGeneratorService::class))->newInstanceWithoutConstructor();
        $videos = (new \ReflectionClass(\Ai\Infrastructure\Services\FalAi\VideoService::class))->newInstanceWithoutConstructor();
        foreach ([$images, $videos] as $service) {
            $property = new \ReflectionProperty($service, 'cdn');
            $property->setValue($service, $cdn);
        }
        $call = static fn(object $service, string $method, array $params): mixed
            => (new \ReflectionMethod($service, $method))->invoke($service, $params);

        self::assertNull($call($images, 'resolveSourceImageUrl', $image->params));
        self::assertNull($call($videos, 'resolveSourceVideoUrl', $video->params));
        self::assertNull($call($videos, 'resolveSourceAudioUrl', $video->params));
        self::assertFalse($call($videos, 'hasSourceVideoParams', $video->params));
        self::assertFalse($call($videos, 'hasSourceAudioParams', $video->params));

        // Control: unfiltered, a URL is forwarded as the provider source.
        self::assertSame(
            'https://cdn.test/ws-b/u/x.image',
            $call($images, 'resolveSourceImageUrl', ['source_image_url' => 'https://cdn.test/ws-b/u/x.image'])
        );
    }

    /** @return array<string,string> what a forged request would point at */
    private static function forged(string $kind): array
    {
        return [
            "source_{$kind}_object_key" => "ws-b/u/x.$kind",
            "source_{$kind}_url" => "https://cdn.test/ws-b/u/x.$kind",
            "source_{$kind}_filename" => "x.$kind",
            "source_{$kind}_content_type" => "$kind/x",
        ];
    }

    private function upload(string $name, string $type): \Psr\Http\Message\UploadedFileInterface
    {
        return (new UploadedFileFactory())->createUploadedFile(
            (new StreamFactory())->createStream('bytes'),
            5,
            UPLOAD_ERR_OK,
            $name,
            $type
        );
    }

    private function dispatchImage(
        LibraryItemRepositoryInterface $repo,
        ServerRequest $request,
        ?PresetAccessControl $presets = null,
    ): GenerateImageCommand {
        [$dispatcher, $sent] = $this->capturingDispatcher();
        $handler = new ImagesApi(
            $this->validator(), $dispatcher, $repo, $this->createStub(CdnInterface::class),
            $this->accessControl(), $this->createStub(FileService::class), new StreamFactory(),
            new UploadedFileFactory(), $presets ?? $this->createStub(PresetAccessControl::class),
            new PresetRequestComposer(),
        );

        return $this->sentCommand(fn() => $handler->handle($request), $sent);
    }

    private function dispatchVideo(LibraryItemRepositoryInterface $repo, ServerRequest $request): GenerateVideoCommand
    {
        [$dispatcher, $sent] = $this->capturingDispatcher();
        $handler = new VideoApi(
            $this->validator(), $dispatcher, $repo, $this->createStub(CdnInterface::class),
            $this->accessControl(), $this->createStub(FileService::class), new StreamFactory(),
            new UploadedFileFactory(), $this->createStub(PresetAccessControl::class),
            new PresetRequestComposer(),
        );

        return $this->sentCommand(fn() => $handler->handle($request), $sent);
    }

    /** @return array{Dispatcher&MockObject, \ArrayObject<int,object>} */
    private function capturingDispatcher(): array
    {
        $sent = new \ArrayObject();
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->willReturnCallback(
            function (object $cmd) use ($sent): never {
                $sent[] = $cmd;
                throw new \OutOfRangeException('stop after dispatch');
            }
        );

        return [$dispatcher, $sent];
    }

    private function sentCommand(callable $handle, \ArrayObject $sent): object
    {
        try {
            $handle();
        } catch (\OutOfRangeException) {
        }
        self::assertCount(1, $sent, 'the command reaches the dispatcher');

        return $sent[0];
    }

    private function assertVideoBoundaryRejects(
        AbstractLibraryItemEntity $source,
        string $field,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('getAdapterLookupKey');
        $cdn->expects(self::never())->method('getUrl');

        $handler = new VideoApi(
            $this->validator(),
            $dispatcher,
            $this->repositoryReturning($source),
            $cdn,
            $this->accessControl(),
            $this->createStub(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $this->createStub(PresetAccessControl::class),
            $this->createStub(PresetRequestComposer::class),
        );

        $error = $this->captureNotFound(fn() => $handler->handle(
            $this->request($workspace, $user, [
                'model' => 'target-video',
                $field => (string) $source->getId(),
            ])
        ));

        self::assertSame($field, $error->param);
        self::assertSame('resource_not_found', $error->errorCode);
    }

    /**
     * Whoever builds the command, a derived source key without the id it came
     * from is refused before billing, provider or persistence.
     *
     * @return iterable<string,array{string,string,string}>
     */
    public static function derivedKeysWithoutTheirId(): iterable
    {
        foreach (['image', 'video'] as $command) {
            foreach (['image', 'video', 'audio'] as $kind) {
                foreach (['object_key', 'url'] as $suffix) {
                    yield "$command command, $kind $suffix" => [$command, "source_{$kind}_{$suffix}", 'ws-b/u/x'];
                }
            }
        }
    }

    /** @dataProvider derivedKeysWithoutTheirId */
    public function testACommandCarryingADerivedKeyWithoutItsIdIsRefused(string $command, string $key, string $value): void
    {
        [, $colleague, $workspace] = $this->sharedActors();
        $factory = $this->providerFactoryWithNoCalls();
        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo->expects(self::never())->method(self::anything());
        $args = [
            new Titler($factory), $factory, $this->createStub(WorkspaceRepositoryInterface::class),
            $this->createStub(UserRepositoryInterface::class), $repo,
            $this->billingWithNoCalls(), $this->inputsWithNoWrites(), new LibraryItemReadPolicy(),
        ];
        [$handler, $cmd] = $command === 'image'
            ? [new GenerateImageCommandHandler(...$args), new GenerateImageCommand($workspace, $colleague, 'target-image')]
            : [new GenerateVideoCommandHandler(...$args), new GenerateVideoCommand($workspace, $colleague, 'target-video')];
        $cmd->param($key, $value);

        $this->expectException(\Ai\Domain\Exceptions\DomainException::class);
        $handler->handle($cmd);
    }

    private function assertVideoCommandRejects(
        AbstractLibraryItemEntity $source,
        string $field,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        $factory = $this->providerFactoryWithNoCalls();
        $handler = new GenerateVideoCommandHandler(
            new Titler($factory),
            $factory,
            $this->createStub(WorkspaceRepositoryInterface::class),
            $this->createStub(UserRepositoryInterface::class),
            $this->repositoryReturning($source, expectNoAdd: true),
            $this->billingWithNoCalls(),
            $this->inputsWithNoWrites(),
            new LibraryItemReadPolicy(),
        );

        $command = new GenerateVideoCommand($workspace, $user, 'target-video');
        $command->param($field, (string) $source->getId());

        try {
            $handler->handle($command);
            self::fail('A private source must be rejected by the command layer.');
        } catch (LibraryItemNotFoundException) {
            self::assertTrue(true);
        }
    }

    private function repositoryReturning(
        AbstractLibraryItemEntity $source,
        bool $expectNoAdd = false,
    ): LibraryItemRepositoryInterface&MockObject {
        $repo = $this->createMock(LibraryItemRepositoryInterface::class);
        $repo
            ->expects(self::once())
            ->method('ofId')
            ->with(self::callback(
                fn($id): bool => (string) $id === (string) $source->getId()
            ))
            ->willReturn($source);

        if ($expectNoAdd) {
            $repo->expects(self::never())->method('add');
        }

        return $repo;
    }

    private function providerFactoryWithNoCalls(): AiServiceFactoryInterface&MockObject
    {
        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::never())->method('create');

        return $factory;
    }

    /** Input media must not be stored for a request that is refused. */
    private function inputsWithNoWrites(): InputMediaStore
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('write');

        return new InputMediaStore($cdn, new ImageUploadHelper());
    }

    private function billingWithNoCalls(): BillingService&MockObject
    {
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::never())->method('assertCanConsume');
        $billing->expects(self::never())->method('consume');

        return $billing;
    }

    private function validator(): Validator&MockObject
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        return $validator;
    }

    private function accessControl(): LibraryItemAccessControl
    {
        return new LibraryItemAccessControl(
            $this->createStub(Dispatcher::class),
            new LibraryItemReadPolicy()
        );
    }

    private function request(
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $payload,
    ): ServerRequest {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withParsedBody($payload);
    }

    /** @return array{UserEntity,UserEntity,WorkspaceEntity} */
    private function sharedActors(): array
    {
        $owner = $this->user('source-owner@example.test');
        $workspace = $owner->getCurrentWorkspace();
        $colleague = $this->user('source-colleague@example.test');
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        return [$owner, $colleague, $workspace];
    }

    private function composition(
        WorkspaceEntity $workspace,
        UserEntity $owner,
    ): CompositionEntity {
        return new CompositionEntity(
            $workspace,
            $owner,
            new Model('source-audio'),
            new Title('Private audio'),
            new CompositionDetails(),
            new FileEntity(
                new Storage('test'),
                new ObjectKey('private/source.mp3'),
                new Url('https://cdn.example.test/private/source.mp3'),
                new Size(10)
            ),
            visibility: Visibility::PRIVATE,
        );
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(
            new Email($email),
            new FirstName('Source'),
            new LastName('Tester')
        );
    }

    private function captureNotFound(callable $callback): NotFoundException
    {
        try {
            $callback();
            self::fail('A not-found response was expected.');
        } catch (NotFoundException $error) {
            return $error;
        }
    }
}
