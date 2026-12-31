<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Commands\GenerateImageCommand;
use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\CompositionDetails;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Ai\Infrastructure\Services\FalAi\ImageGeneratorService;
use Ai\Infrastructure\Services\FalAi\VideoService;
use Ai\Infrastructure\Services\StudioBrief;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\BlurHash;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\RequestHandlers\Api\Ai\ImagesApi;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * R-A1, audit additions: the Studio flows on CDN storage (the real one), list
 * values a form client sends, and the media-input URL path.
 */
final class SourceKeyServerOnlyTest extends TestCase
{
    /** Library image edit on CDN storage: the server writes the object key, name and type. */
    public function testImageEditFromTheLibraryOnTheCdnWritesTheDerivedKeys(): void
    {
        [$user, $workspace] = $this->actor();
        $source = new ImageEntity($workspace, $user, new Model('source-image'));
        $source->setOutputFile(new ImageFileEntity(
            new Storage('cdn'), new ObjectKey('ws-a/u/mine.webp'), new Url('https://stale.test/mine.webp'),
            new Size(100), new Width(1), new Height(1), new BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        ));

        $cmd = $this->image($this->repo([$source]), $this->request($workspace, $user, [
            'model' => 'target-image',
            'source_image_id' => (string) $source->getId(),
            'source_image_object_key' => 'ws-b/u/theirs.png',
        ]));

        self::assertSame('ws-a/u/mine.webp', $cmd->params['source_image_object_key']);
        self::assertSame('mine.webp', $cmd->params['source_image_filename']);
        self::assertSame('image/webp', $cmd->params['source_image_content_type']);
        self::assertSame('https://cdn.test/ws-a/u/mine.webp', $cmd->params['source_image_url']);
        self::assertSame('images', $cmd->params['source_image_target']);
    }

    /** Video remix with a video and an audio source, both on CDN storage. */
    public function testVideoRemixWithVideoAndAudioOnTheCdnWritesTheDerivedKeys(): void
    {
        [$user, $workspace] = $this->actor();
        $video = new VideoEntity($workspace, $user, new Model('source-video'));
        $video->setOutputFile(new FileEntity(
            new Storage('cdn'), new ObjectKey('ws-a/u/mine.webm'), new Url('https://stale.test/mine.webm'), new Size(10)
        ));
        $audio = new CompositionEntity(
            $workspace, $user, new Model('source-audio'), new Title('Mine'), new CompositionDetails(),
            new FileEntity(new Storage('cdn'), new ObjectKey('ws-a/u/mine.wav'), new Url('https://stale.test/mine.wav'), new Size(10)),
        );

        $cmd = $this->video($this->repo([$video, $audio]), $this->request($workspace, $user, [
            'model' => 'target-video',
            'source_video_id' => (string) $video->getId(),
            'source_audio_id' => (string) $audio->getId(),
            'source_video_object_key' => 'ws-b/u/theirs.mp4',
            'source_audio_object_key' => 'ws-b/u/theirs.mp3',
        ]));

        // Order-insensitive: this checks the remix still works, not where keys land.
        self::assertEquals([
            'source_video_object_key' => 'ws-a/u/mine.webm',
            'source_video_filename' => 'mine.webm',
            'source_video_content_type' => 'video/webm',
            'source_video_url' => 'https://cdn.test/ws-a/u/mine.webm',
            'source_video_target' => 'media:video',
            'source_audio_object_key' => 'ws-a/u/mine.wav',
            'source_audio_filename' => 'mine.wav',
            'source_audio_content_type' => 'audio/wav',
            'source_audio_url' => 'https://cdn.test/ws-a/u/mine.wav',
            'source_audio_target' => 'media:audio',
        ], array_filter(
            $cmd->params,
            fn($key) => (str_starts_with((string) $key, 'source_video_') || str_starts_with((string) $key, 'source_audio_'))
                && !str_ends_with((string) $key, '_id'),
            ARRAY_FILTER_USE_KEY
        ));
    }

    /**
     * A form posting `source_image_url[]=x` is parsed into a list under the
     * plain key. The value is a list, not a string; it must not get through.
     */
    public function testAListValueForAServerOnlyKeyIsDroppedOnBothEndpoints(): void
    {
        [$user, $workspace] = $this->actor();
        $forged = [
            'source_image_object_key' => ['ws-b/u/x.png'],
            'source_image_url' => ['https://cdn.test/ws-b/u/x.png'],
            'source_video_object_key' => ['ws-b/u/x.mp4'],
            'source_video_url' => ['https://cdn.test/ws-b/u/x.mp4'],
            'source_audio_object_key' => ['ws-b/u/x.mp3'],
            'source_audio_url' => ['https://cdn.test/ws-b/u/x.mp3'],
        ];

        $image = $this->image($this->repo([]), $this->request($workspace, $user, ['model' => 'm', 'prompt' => 'p'] + $forged));
        $video = $this->video($this->repo([]), $this->request($workspace, $user, ['model' => 'm', 'prompt' => 'p'] + $forged));

        self::assertSame([], array_intersect_key($image->params, $forged));
        self::assertSame([], array_intersect_key($video->params, $forged));
    }

    /**
     * The same file, named as a model's media input (`image`, `video`,
     * `audio`, ...) with a URL instead of a `source_*_url`, reaches the
     * provider as is. Media inputs come from uploads (`media_<key>`) or a
     * checked library id; a client URL on the input key gets around both.
     *
     * Fails on this branch: this is the gap the audit reports.
     */
    public function testAClientUrlOnAMediaInputKeyNeverReachesTheProvider(): void
    {
        [$user, $workspace] = $this->actor();
        $theirs = 'https://cdn.test/ws-b/u/theirs';

        $image = $this->image($this->repo([]), $this->request($workspace, $user, [
            'model' => 'm', 'prompt' => 'p', 'image' => "$theirs.png", 'references' => ["$theirs.png"],
        ]));
        // The handler refuses a raw `video` outright (#723); the service must still not read one, should a
        // command carrying it ever reach it by another road (an Agent, a brief).
        try {
            $this->video($this->repo([]), $this->request($workspace, $user, [
                'model' => 'm', 'prompt' => 'p', 'video' => "$theirs.mp4",
            ]));
            self::fail('A raw video field must be refused by the handler.');
        } catch (\Presentation\Exceptions\UnprocessableEntityException $refused) {
            self::assertSame('video', $refused->param);
        }
        $video = $this->video($this->repo([]), $this->request($workspace, $user, [
            'model' => 'm', 'prompt' => 'p', 'audio' => "$theirs.mp3",
        ]));
        $video->param('video', "$theirs.mp4");

        $images = (new \ReflectionClass(ImageGeneratorService::class))->newInstanceWithoutConstructor();
        $videos = (new \ReflectionClass(VideoService::class))->newInstanceWithoutConstructor();
        $imageInputs = new \ReflectionMethod($images, 'resolveMediaInputUrls');
        $videoInputs = new \ReflectionMethod($videos, 'resolveMediaInputUrls');

        foreach ([['key' => 'image', 'field' => 'image_url'], ['key' => 'references', 'field' => 'image_urls', 'limit' => 4]] as $input) {
            self::assertSame([], $imageInputs->invoke($images, $image->params, $input, $workspace, $user), "image input {$input['key']}");
        }
        foreach ([['key' => 'video', 'field' => 'video_url'], ['key' => 'audio', 'field' => 'audio_url']] as $input) {
            self::assertSame([], $videoInputs->invoke($videos, $video->params, $input, $workspace, $user), "video input {$input['key']}");
        }
    }

    /** The chat's Studio brief is browser data too: the same URL on a media key stays out. */
    public function testABriefNeverCarriesAUrlOnAMediaInputKey(): void
    {
        [$user, $workspace] = $this->actor();
        $brief = StudioBrief::fromArray(['kind' => 'video', 'model' => 'fal-ai/kling', 'params' => [
            'duration' => '5',
            'video' => 'https://cdn.test/ws-b/u/theirs.mp4',
        ]]);
        $cmd = new GenerateVideoCommand($workspace, $user, 'fal-ai/kling');
        $brief->apply($cmd);

        $videos = (new \ReflectionClass(VideoService::class))->newInstanceWithoutConstructor();
        self::assertSame([], (new \ReflectionMethod($videos, 'resolveMediaInputUrls'))
            ->invoke($videos, $cmd->params, ['key' => 'video', 'field' => 'video_url'], $workspace, $user));
    }

    /** A preset can pin settings, and so can an Agent: neither gets a URL to the provider as a media input. */
    public function testAPinnedOrAgentUrlOnAMediaInputKeyNeverReachesTheProvider(): void
    {
        [$user, $workspace] = $this->actor();
        $pinned = (new \Preset\Domain\ValueObjects\Settings(['params' => [
            'video' => 'https://cdn.test/ws-b/x.mp4', 'mask' => 'data:image/png;base64,AAAA',
        ]]))->getParams();

        $videos = (new \ReflectionClass(VideoService::class))->newInstanceWithoutConstructor();
        $images = (new \ReflectionClass(ImageGeneratorService::class))->newInstanceWithoutConstructor();
        self::assertSame([], (new \ReflectionMethod($videos, 'resolveMediaInputUrls'))
            ->invoke($videos, $pinned, ['key' => 'video', 'field' => 'video_url'], $workspace, $user));
        self::assertSame([], (new \ReflectionMethod($images, 'resolveMediaInputUrls'))
            ->invoke($images, $pinned, ['key' => 'mask', 'field' => 'mask_url'], $workspace, $user));
    }

    /**
     * Every spelling of a URL the fal services accept (normalizeUrlList trims,
     * reads the scheme case-insensitively and takes http as well as https,
     * and any item of a list) must be dropped too: the provider would get it.
     *
     * @return iterable<string,array{mixed}>
     */
    public static function urlSpellings(): iterable
    {
        $u = 'cdn.test/ws-b/x.png';
        yield 'upper-case scheme' => ["HTTPS://$u"];
        yield 'plain http' => ["http://$u"];
        yield 'leading space' => ["  https://$u"];
        yield 'trailing spaces' => ["https://$u \t"];
        yield 'URL second in a list' => [['not-a-url', "https://$u"]];
        yield 'leading NUL, trimmed by the resolver' => ["\0https://$u"];
    }

    /** @dataProvider urlSpellings */
    public function testNoSpellingOfAUrlOnAMediaInputKeyReachesTheProvider(mixed $value): void
    {
        [$user, $workspace] = $this->actor();
        $images = (new \ReflectionClass(ImageGeneratorService::class))->newInstanceWithoutConstructor();
        $inputs = new \ReflectionMethod($images, 'resolveMediaInputUrls');

        $cmd = $this->image($this->repo([]), $this->request($workspace, $user, ['model' => 'm', 'prompt' => 'p', 'references' => $value]));

        self::assertSame([], $inputs->invoke($images, $cmd->params, ['key' => 'references', 'field' => 'image_urls', 'limit' => 4], $workspace, $user));
    }

    /** @param list<object> $items */
    private function repo(array $items): LibraryItemRepositoryInterface
    {
        $repo = $this->createStub(LibraryItemRepositoryInterface::class);
        $repo->method('ofId')->willReturnCallback(function ($id) use ($items) {
            foreach ($items as $item) {
                if ((string) $item->getId() === (string) $id) {
                    return $item;
                }
            }
            throw new \Ai\Domain\Exceptions\LibraryItemNotFoundException($id);
        });

        return $repo;
    }

    private function cdn(): CdnInterface
    {
        $cdn = $this->createStub(CdnInterface::class);
        $cdn->method('getAdapterLookupKey')->willReturn('cdn');
        $cdn->method('getUrl')->willReturnCallback(fn(string $path) => 'https://cdn.test/' . $path);
        $cdn->method('getTemporaryUrl')->willReturnCallback(fn(string $path) => 'https://cdn.test/' . $path);

        return $cdn;
    }

    private function image(LibraryItemRepositoryInterface $repo, ServerRequest $request): GenerateImageCommand
    {
        [$dispatcher, $sent] = $this->capture();
        try {
            (new ImagesApi(
                $this->createStub(Validator::class), $dispatcher, $repo, $this->cdn(),
                new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
                $this->createStub(FileService::class), new StreamFactory(), new UploadedFileFactory(),
                $this->createStub(PresetAccessControl::class), new PresetRequestComposer(),
            ))->handle($request);
        } catch (\OutOfRangeException) {
        }

        return $this->sent($sent);
    }

    private function video(LibraryItemRepositoryInterface $repo, ServerRequest $request): GenerateVideoCommand
    {
        [$dispatcher, $sent] = $this->capture();
        try {
            (new VideoApi(
                $this->createStub(Validator::class), $dispatcher, $repo, $this->cdn(),
                new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
                $this->createStub(FileService::class), new StreamFactory(), new UploadedFileFactory(),
                $this->createStub(PresetAccessControl::class), new PresetRequestComposer(),
            ))->handle($request);
        } catch (\OutOfRangeException) {
        }

        return $this->sent($sent);
    }

    /** @return array{Dispatcher, \ArrayObject<int,object>} */
    private function capture(): array
    {
        $sent = new \ArrayObject();
        $dispatcher = $this->createStub(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $cmd) use ($sent): never {
            $sent[] = $cmd;
            throw new \OutOfRangeException('stop after dispatch');
        });

        return [$dispatcher, $sent];
    }

    private function sent(\ArrayObject $sent): object
    {
        self::assertCount(1, $sent, 'the command reaches the dispatcher');

        return $sent[0];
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
    private function actor(): array
    {
        $user = new UserEntity(new Email('source-owner@example.test'), new FirstName('Source'), new LastName('Tester'));

        return [$user, $user->getCurrentWorkspace()];
    }
}
