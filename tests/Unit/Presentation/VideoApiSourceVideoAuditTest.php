<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Audit of #723: the cases VideoApiSourceVideoTest leaves open. Belongs beside it, in
 * tests/Unit/Presentation/ (or merged into it).
 *
 * The cards in base.json name every video input with "video" in its key AND a video/* mime, so a
 * handler deciding by key name, or ignoring the no-mime fallback, passes every real-card test. The
 * cards here break that tie on purpose.
 */
final class VideoApiSourceVideoAuditTest extends TestCase
{
    /** Exact match only: the service places the video by exact key (VideoService::resolveMediaInputUrls),
     * so any looser match on the handler side is the silent drop of #723 again. Catches: str_contains match. */
    public function testANearMissOfAVideoInputNameIsRefused(): void
    {
        [$user, $workspace] = $this->actors();
        foreach (['media:video2', 'media:videos', 'media:media:video', 'video_url', 'media:reference_video'] as $target) {
            $error = $this->refused($workspace, $user, ['model' => 'bytedance/seedance-2.5', 'source_video_target' => $target]);
            self::assertSame('source_video_target', $error->param, $target);
        }
    }

    /** Catches: deciding by the key name instead of the mime, and dropping the no-mime fallback. */
    public function testAVideoInputIsTheOneThatTakesAVideoMimeNotTheOneNamedVideo(): void
    {
        [$user, $workspace] = $this->actors();
        $registry = $this->registryOf([$this->card('audit/mime', 'video', [
            ['key' => 'clip', 'mime' => ['video/mp4', 'video/quicktime']],
            ['key' => 'video_poster', 'mime' => ['image/png', 'image/jpeg']],
            ['key' => 'video'],
            ['key' => 'still'],
        ])]);

        foreach (['media:clip', 'clip', 'media:video'] as $target) {
            $cmd = $this->accepted($workspace, $user, ['model' => 'audit/mime', 'source_video_target' => $target], $registry);
            self::assertSame($target, $cmd->params['source_video_target']);
            self::assertSame('https://cdn.test/source.mp4', $cmd->params['source_video_url']);
        }

        foreach (['media:video_poster', 'media:still'] as $target) {
            $error = $this->refused($workspace, $user, ['model' => 'audit/mime', 'source_video_target' => $target], $registry);
            self::assertSame('source_video_target', $error->param, $target);
            self::assertStringContainsString('media:clip, media:video', $error->getMessage());
        }
    }

    /** A card naming its input by `field` only is read like the service reads it. Catches: `field` fallback dropped. */
    public function testAnInputNamedByFieldOnlyStillTakesTheVideo(): void
    {
        [$user, $workspace] = $this->actors();
        $registry = $this->registryOf([$this->card('audit/field', 'video', [
            ['field' => 'source_clip', 'mime' => ['video/mp4']],
        ])]);

        $cmd = $this->accepted($workspace, $user, ['model' => 'audit/field', 'source_video_target' => 'media:source_clip'], $registry);
        self::assertSame('media:source_clip', $cmd->params['source_video_target']);
    }

    /** Only the video card of a key counts. Catches: the `type === video` filter dropped. */
    public function testAnImageCardSharingTheKeyIsNotReadForTheVideoModel(): void
    {
        [$user, $workspace] = $this->actors();
        $registry = $this->registryOf([
            $this->card('audit/dup', 'image', []),
            $this->card('audit/dup', 'video', [['key' => 'video', 'mime' => ['video/mp4']]]),
        ]);

        $cmd = $this->accepted($workspace, $user, ['model' => 'audit/dup'], $registry);
        self::assertSame('media:video', $cmd->params['source_video_target']);
    }

    /** A model the registry does not know is left to the generation, which refuses it. Pins the null branch. */
    public function testAModelTheRegistryDoesNotKnowIsNotRefusedHere(): void
    {
        [$user, $workspace] = $this->actors();
        $cmd = $this->accepted($workspace, $user, ['model' => 'audit/unknown', 'source_video_target' => 'media:nope'], $this->registryOf([]));
        self::assertSame('media:nope', $cmd->params['source_video_target']);
    }

    /**
     * The raw `video` refusal comes first: no library item is read for a request that is refused anyway.
     * The existing test asserts `ofId` is never called, but none of its payloads carries a library id, so
     * that assertion holds whatever the order. Catches: refusal moved after source/frame resolution.
     */
    public function testARawVideoIsRefusedBeforeAnyLibraryItemIsRead(): void
    {
        [$user, $workspace] = $this->actors();
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->expects(self::never())->method('ofId');

        try {
            $this->handler($dispatcher, $repository, $this->realRegistry())->handle($this->request($workspace, $user, [
                'model' => 'bytedance/seedance-2.5',
                'video' => 'https://cdn.test/any.mp4',
                'source_video_id' => '0b8f2f1e-5a0e-4c7b-9d6c-1f2e3d4c5b6a',
                'frame_library_item_ids' => ['5d2c3b4a-1e0f-4a9b-8c7d-6e5f4a3b2c1d'],
            ]));
            self::fail('A raw video field must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('video', $error->param);
        }
    }

    /** `video: []` (an empty JSON list) is as empty as `video: ""`. Catches: [] treated as a raw video. */
    public function testAnEmptyVideoListIsNotARawVideo(): void
    {
        [$user, $workspace] = $this->actors();
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')
            ->willReturnCallback(static fn (GenerateVideoCommand $c): VideoEntity => new VideoEntity($workspace, $user, $c->model));

        $this->handler($dispatcher, $this->createMock(LibraryItemRepositoryInterface::class), $this->realRegistry())
            ->handle($this->request($workspace, $user, ['model' => 'bytedance/seedance-2.5', 'video' => []]));
    }

    /**
     * A locked preset may pin `source_video_target` (it is a public key, Settings::getParams keeps it).
     * The check after compose must read that pinned target, not the client's. Kling v4 has no `video`
     * input, so the client's default would be refused; the preset's `media:reference_videos` is valid.
     * Catches: the post-compose check reading the payload's target instead of the composed params.
     */
    public function testALockedPresetsPinnedTargetIsTheOneChecked(): void
    {
        [$user, $workspace] = $this->actors();
        $pinned = $this->lockedPreset('kling/v4', ['source_video_target' => 'media:reference_videos']);

        $cmd = $this->accepted($workspace, $user, ['model' => 'kling/v4', 'preset' => 'preset-id'], $this->realRegistry(), $pinned);
        self::assertSame('media:reference_videos', $cmd->params['source_video_target']);

        $error = $this->refused($workspace, $user, [
            'model' => 'bytedance/seedance-2.5',
            'preset' => 'preset-id',
            'source_video_target' => 'media:video',
        ], null, $this->lockedPreset('bytedance/seedance-2.5', ['source_video_target' => 'media:nope']));
        self::assertSame('source_video_target', $error->param);
        self::assertStringContainsString('media:nope', $error->getMessage());
    }

    /** A setting may list a value that looks like a file name: that value is a setting, any other one is not. */
    public function testAListedValueThatLooksLikeAFileIsASettingValue(): void
    {
        [$user, $workspace] = $this->actors();
        $card = ['type' => 'video', 'key' => 'audit/listed', 'config' => [
            'params' => [['key' => 'overlay', 'options' => [['value' => 'logo.png', 'label' => 'Logo'], ['value' => 'none', 'label' => 'None']]]],
            'media_inputs' => [['key' => 'clip', 'mime' => ['video/mp4']]],
        ]];
        $registry = $this->registryOf([$card]);
        $send = function (string $value, bool $expectDispatch) use ($user, $workspace, $registry): void {
            $dispatcher = $this->createMock(Dispatcher::class);
            $dispatcher->expects($expectDispatch ? self::once() : self::never())->method('dispatch')
                ->willReturnCallback(static fn (GenerateVideoCommand $c): VideoEntity => new VideoEntity($workspace, $user, $c->model));
            $this->handler($dispatcher, $this->createMock(LibraryItemRepositoryInterface::class), $registry)->handle(
                $this->request($workspace, $user, ['model' => 'audit/listed', 'overlay' => $value])
            );
        };

        $send('logo.png', true);
        try {
            $send('other.png', false);
            self::fail('An address or file name that is not a listed value is a file, refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('overlay', $error->param);
            self::assertStringContainsString('is a setting', $error->getMessage());
        }
    }

    /** An input that declares no limit takes one file, as VideoService reads it (`limit ?? 1`). */
    public function testAnInputThatDeclaresNoLimitTakesOneFile(): void
    {
        [$user, $workspace] = $this->actors();
        $registry = $this->registryOf([$this->card('audit/nolimit', 'video', [['key' => 'clip', 'mime' => ['video/mp4']]])]);
        $clip = static fn () => (new UploadedFileFactory())->createUploadedFile(
            (new StreamFactory())->createStream('bytes'),
            5,
            UPLOAD_ERR_OK,
            'x.mp4',
            'video/mp4',
        );
        $send = function (int $files, bool $expectDispatch) use ($user, $workspace, $registry, $clip): void {
            $dispatcher = $this->createMock(Dispatcher::class);
            $dispatcher->expects($expectDispatch ? self::once() : self::never())->method('dispatch')
                ->willReturnCallback(static fn (GenerateVideoCommand $c): VideoEntity => new VideoEntity($workspace, $user, $c->model));
            $this->handler($dispatcher, $this->createMock(LibraryItemRepositoryInterface::class), $registry)->handle(
                $this->request($workspace, $user, ['model' => 'audit/nolimit'])
                    ->withUploadedFiles(['media_clip' => array_map($clip, array_fill(0, $files, 0))])
            );
        };

        $send(1, true);
        try {
            $send(2, false);
            self::fail('Two files on an input with no declared limit must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('media_clip', $error->param);
            self::assertStringContainsString('at most 1 file', $error->getMessage());
        }
    }

    /** @param array<string,mixed> $pinned */
    private function lockedPreset(string $model, array $pinned): \Preset\Domain\Entities\PresetEntity
    {
        return (new \Preset\Domain\Entities\PresetEntity(\Preset\Domain\ValueObjects\Type::VIDEO_GENERATION, new \Preset\Domain\ValueObjects\Title('Locked')))
            ->setModel(new Model($model))
            ->setTemplate(new \Preset\Domain\ValueObjects\Template('a shot'))
            ->setSettings(new \Preset\Domain\ValueObjects\Settings(['params' => $pinned]))
            ->setLocked(true);
    }

    /** @param array<string,mixed> $payload */
    private function refused(WorkspaceEntity $workspace, UserEntity $user, array $payload, ?ModelRegistry $registry = null, ?\Preset\Domain\Entities\PresetEntity $preset = null): UnprocessableEntityException
    {
        $source = $this->libraryVideo($workspace, $user);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->method('ofId')->willReturn($source);

        try {
            $this->handler($dispatcher, $repository, $registry ?? $this->realRegistry(), $preset)
                ->handle($this->request($workspace, $user, $payload + ['source_video_id' => (string) $source->getId()]));
        } catch (UnprocessableEntityException $error) {
            return $error;
        }

        self::fail('The request must be refused with a 422: ' . json_encode($payload));
    }

    /** @param array<string,mixed> $payload */
    private function accepted(WorkspaceEntity $workspace, UserEntity $user, array $payload, ModelRegistry $registry, ?\Preset\Domain\Entities\PresetEntity $preset = null): GenerateVideoCommand
    {
        $source = $this->libraryVideo($workspace, $user);
        $sent = null;
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->willReturnCallback(
            function (GenerateVideoCommand $command) use (&$sent, $workspace, $user): VideoEntity {
                $sent = $command;

                return new VideoEntity($workspace, $user, $command->model);
            }
        );
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->method('ofId')->willReturn($source);

        $this->handler($dispatcher, $repository, $registry, $preset)
            ->handle($this->request($workspace, $user, $payload + ['source_video_id' => (string) $source->getId()]));

        self::assertInstanceOf(GenerateVideoCommand::class, $sent);

        return $sent;
    }

    private function handler(Dispatcher $dispatcher, LibraryItemRepositoryInterface $repository, ModelRegistry $registry, ?\Preset\Domain\Entities\PresetEntity $preset = null): VideoApi
    {
        $presets = $this->createStub(PresetAccessControl::class);
        if ($preset !== null) {
            $presets->method('denyUnlessPlanGrants')->willReturn($preset);
        }

        return new VideoApi(
            $this->createStub(Validator::class),
            $dispatcher,
            $repository,
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $this->createStub(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $presets,
            new PresetRequestComposer(),
            null,
            null,
            $registry,
        );
    }

    private function realRegistry(): ModelRegistry
    {
        $data = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'), true, flags: JSON_THROW_ON_ERROR);

        return $this->registryOf(null, $data['directory']);
    }

    /**
     * @param list<array<string,mixed>>|null $cards
     * @param list<array<string,mixed>>|null $directory
     */
    private function registryOf(?array $cards, ?array $directory = null): ModelRegistry
    {
        $directory ??= [['key' => 'audit', 'models' => $cards ?? []]];
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetExists')->willReturnCallback(static fn (mixed $key): bool => $key === 'directory');
        $registry->method('offsetGet')->willReturnCallback(static fn (mixed $key): mixed => $key === 'directory' ? $directory : null);

        return $registry;
    }

    /**
     * @param list<array<string,mixed>> $inputs
     * @return array<string,mixed>
     */
    private function card(string $key, string $type, array $inputs): array
    {
        return ['type' => $type, 'key' => $key, 'config' => ['media_inputs' => $inputs]];
    }

    private function libraryVideo(WorkspaceEntity $workspace, UserEntity $owner): VideoEntity
    {
        $video = new VideoEntity($workspace, $owner, new Model('source-video'));
        $video->setOutputFile(new FileEntity(
            new Storage('external'),
            new ObjectKey('ws-a/u/source.mp4'),
            new Url('https://cdn.test/source.mp4'),
            new Size(10),
        ));

        return $video;
    }

    /** @param array<string,mixed> $payload */
    private function request(WorkspaceEntity $workspace, UserEntity $user, array $payload): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withParsedBody($payload);
    }

    /** @return array{UserEntity,WorkspaceEntity} */
    private function actors(): array
    {
        $user = new UserEntity(new Email('audit@example.test'), new FirstName('Audit'), new LastName('Tester'));

        return [$user, $user->getCurrentWorkspace()];
    }
}
