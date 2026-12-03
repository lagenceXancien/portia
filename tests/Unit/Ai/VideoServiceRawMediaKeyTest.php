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
use Ai\Infrastructure\Services\StudioBrief;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Laminas\Diactoros\UploadedFileFactory;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Settings;
use Preset\Domain\ValueObjects\Template;
use Preset\Domain\ValueObjects\Title;
use Preset\Domain\ValueObjects\Type;
use ReflectionMethod;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #723: Seedance 2.5 goes to its reference endpoint when a reference video or sound is given. Only a
 * real upload (`media_<key>`) is ever placed in the body, so only one may send the call there: a text
 * value on `reference_videos`, `media_video` or `media_reference_videos` used to switch the endpoint
 * with only the image in the body, and be billed, without the video it stood for.
 *
 * The card is the real one, the service the real VideoService (the fal client is the only double).
 */
final class VideoServiceRawMediaKeyTest extends TestCase
{
    private const MODEL = 'bytedance/seedance-2.5';
    private const REFERENCE_ENDPOINT = '/bytedance/seedance-2.5/reference-to-video';
    private const IMAGE = 'https://cdn.test/woman.png';
    private const ATTACKER = 'https://attacker.test/a.mp4';

    /** @return iterable<string,array{string}> */
    public static function textSpellingsOfAVideo(): iterable
    {
        yield 'reference_videos' => ['reference_videos'];
        yield 'media_video' => ['media_video'];
        yield 'media_reference_videos' => ['media_reference_videos'];
        yield 'video' => ['video'];
    }

    /** @return iterable<string,array{string}> */
    public static function textSpellingsTheHandlerLetsThrough(): iterable
    {
        yield 'reference_videos' => ['reference_videos'];
        yield 'media_video' => ['media_video'];
        yield 'media_reference_videos' => ['media_reference_videos'];
    }

    /** @dataProvider textSpellingsOfAVideo */
    public function testATextValueOnAVideoKeyDoesNotSendTheCallToTheReferenceEndpoint(string $key): void
    {
        [$plainEndpoint] = $this->build(['prompt' => 'p']);
        [$endpoint, $body] = $this->build(['prompt' => 'p', $key => self::ATTACKER]);

        self::assertNotSame(self::REFERENCE_ENDPOINT, $endpoint);
        // As if the key had not been sent: nothing else changes in the request.
        self::assertSame($plainEndpoint, $endpoint);
        self::assertStringNotContainsString('attacker.test', json_encode($body));
        self::assertArrayNotHasKey('video_urls', $body);
    }

    /** @dataProvider textSpellingsOfAVideo */
    public function testTheBriefRoadWithATextVideoKeyDoesNotReachTheReferenceEndpoint(string $key): void
    {
        $user = $this->user();
        $cmd = new GenerateVideoCommand($user->getCurrentWorkspace(), $user, self::MODEL);
        $brief = StudioBrief::fromArray(['kind' => 'video', 'model' => self::MODEL, 'params' => [$key => self::ATTACKER]]);
        $brief->apply($cmd);

        [$endpoint, $body] = $this->build($cmd->params);

        self::assertNotSame(self::REFERENCE_ENDPOINT, $endpoint);
        self::assertStringNotContainsString('attacker.test', json_encode($body));
    }

    public function testARealUploadedReferenceVideoStillSendsTheCallToTheReferenceEndpoint(): void
    {
        foreach (['media_reference_videos', 'media_video'] as $key) {
            [$endpoint, $body] = $this->build(['prompt' => 'p', $key => [$this->uploadedVideo()]]);

            self::assertSame(self::REFERENCE_ENDPOINT, $endpoint, $key);
            self::assertStringContainsString('https://fal.cdn.test/clip.mp4', json_encode($body, JSON_UNESCAPED_SLASHES), $key);
            // The image goes along as a reference, not as the start frame.
            self::assertSame([self::IMAGE], $body['image_urls'] ?? null, $key);
        }

        // A single upload, not wrapped in a list, is an upload as well.
        [$endpoint, $body] = $this->build(['prompt' => 'p', 'media_reference_videos' => $this->uploadedVideo()]);
        self::assertSame(self::REFERENCE_ENDPOINT, $endpoint);
        self::assertSame([self::IMAGE], $body['image_urls'] ?? null);
    }

    public function testAnEmptyListOrANonUploadOnTheMediaKeyIsNotAnUpload(): void
    {
        foreach ([[], [''], ['https://cdn.test/a.mp4'], [null]] as $value) {
            [$endpoint] = $this->build(['prompt' => 'p', 'media_reference_videos' => $value]);

            self::assertNotSame(self::REFERENCE_ENDPOINT, $endpoint, json_encode($value));
        }
    }

    /** @dataProvider textSpellingsTheHandlerLetsThrough */
    public function testThroughTheRealHandlerATextVideoKeyIsRefusedBeforeTheServiceIsReached(string $key): void
    {
        try {
            $this->throughTheHandler(['model' => self::MODEL, 'prompt' => 'p', $key => self::ATTACKER]);
            self::fail('A text value on a media input must be refused by the handler.');
        } catch (\Presentation\Exceptions\UnprocessableEntityException $refused) {
            self::assertSame($key, $refused->param);
        }
    }

    public function testThroughTheRealHandlerThenTheRealServiceAnUploadedVideoBesideAnImageIsAReferenceBody(): void
    {
        $cmd = $this->throughTheHandler(
            ['model' => self::MODEL, 'prompt' => 'p'],
            ['media_reference_videos' => [$this->uploadedVideo()]],
        );

        [$endpoint, $body] = $this->build($cmd->params);

        self::assertSame(self::REFERENCE_ENDPOINT, $endpoint);
        self::assertContains('https://fal.cdn.test/clip.mp4', $body['video_urls'] ?? []);
    }

    public function testAPresetPinningATextVideoKeyIsRefusedByTheHandler(): void
    {
        $preset = (new PresetEntity(Type::VIDEO_GENERATION, new Title('Pinned')))
            ->setModel(new Model(self::MODEL))
            ->setTemplate(new Template('a shot'))
            ->setSettings(new Settings(['params' => ['reference_videos' => self::ATTACKER]]))
            ->setLocked(true);

        try {
            $this->throughTheHandler(['preset' => 'preset-id'], [], $preset);
            self::fail('A pinned text value on a media input must be refused by the handler.');
        } catch (\Presentation\Exceptions\UnprocessableEntityException $refused) {
            self::assertSame('reference_videos', $refused->param);
        }

        // Should such params reach the service by another road (they do not go through the handler), it
        // still leaves them out rather than send the call to the reference endpoint: see the spellings above.
    }

    /**
     * One image upload is always sent beside the payload, as the Studio does.
     *
     * @param array<string,mixed> $payload
     * @param array<string,list<UploadedFile>> $uploads
     */
    private function throughTheHandler(array $payload, array $uploads = [], ?PresetEntity $preset = null): GenerateVideoCommand
    {
        $user = $this->user();
        $workspace = $user->getCurrentWorkspace();
        $sent = null;
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            function (GenerateVideoCommand $command) use (&$sent, $workspace, $user): VideoEntity {
                $sent = $command;

                return new VideoEntity($workspace, $user, $command->model);
            }
        );
        $presets = $this->createStub(PresetAccessControl::class);
        if ($preset !== null) {
            $presets->method('denyUnlessPlanGrants')->willReturn($preset);
        }

        $handler = new VideoApi(
            $this->createStub(Validator::class),
            $dispatcher,
            $this->createStub(LibraryItemRepositoryInterface::class),
            $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $this->createStub(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $presets,
            new PresetRequestComposer(),
            null,
            null,
            $this->registry(),
        );

        $uploads['frames'] = [$this->uploaded('start.png', $this->png(), 'image/png')];
        $handler->handle(
            (new ServerRequest())
                ->withAttribute(WorkspaceEntity::class, $workspace)
                ->withAttribute(UserEntity::class, $user)
                ->withUploadedFiles($uploads)
                ->withParsedBody($payload)
        );

        self::assertInstanceOf(GenerateVideoCommand::class, $sent);

        return $sent;
    }

    /**
     * The request body the real service builds for the real card. One image is the start frame, as the
     * handler gives it (an upload); every upload goes to fal as `https://fal.cdn.test/…`.
     *
     * @param array<string,mixed> $params
     * @return array{0:string,1:array<string,mixed>}
     */
    private function build(array $params): array
    {
        if (!isset($params['frames'])) {
            $params['frames'] = [$this->uploaded('start.png', $this->png(), 'image/png')];
        }

        $client = $this->createMock(FalAiClient::class);
        $client->method('uploadFileToCdn')->willReturnCallback(
            static fn (string $contents, string $filename, string $type): string => str_starts_with($type, 'video/')
                ? 'https://fal.cdn.test/clip.mp4'
                : self::IMAGE
        );
        $service = new VideoService(
            $client,
            new Helper('example.test', '1'),
            $this->createMock(CostCalculator::class),
            $this->createMock(ModelRegistry::class),
            $this->createMock(CdnInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(KlingVoiceService::class),
        );

        $method = new ReflectionMethod($service, 'buildRequestPayload');
        $method->setAccessible(true);

        return $method->invoke($service, $this->card(), new Model(self::MODEL), $params, null, null);
    }

    private function registry(): ModelRegistry
    {
        $directory = $this->data()['directory'];
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetExists')->willReturn(true);
        $registry->method('offsetGet')->willReturnCallback(static fn ($key) => $key === 'directory' ? $directory : null);

        return $registry;
    }

    /** @return array<string,mixed> */
    private function card(): array
    {
        foreach ($this->data()['directory'] as $service) {
            foreach ($service['models'] ?? [] as $model) {
                if (($model['key'] ?? null) === self::MODEL) {
                    return $model;
                }
            }
        }

        self::fail('The Seedance 2.5 card is not in the registry.');
    }

    /** @return array<string,mixed> */
    private function data(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    private function user(): UserEntity
    {
        return new UserEntity(new Email('raw-key@example.test'), new FirstName('Raw'), new LastName('Key'));
    }

    private function uploadedVideo(): UploadedFile
    {
        $mp4 = pack('N', 20) . 'ftypisom' . pack('N', 0) . 'isom' . pack('N', 8) . 'mdat';

        return $this->uploaded('clip.mp4', $mp4, 'video/mp4');
    }

    private function uploaded(string $name, string $contents, string $type): UploadedFile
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
        $image = imagecreatetruecolor(1, 1);
        ob_start();
        imagepng($image);
        $contents = (string) ob_get_clean();
        imagedestroy($image);

        return $contents;
    }
}
