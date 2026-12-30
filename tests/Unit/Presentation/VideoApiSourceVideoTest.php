<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Application\Commands\GenerateVideoCommand;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Visibility;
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
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\RequestHandlers\Api\Ai\VideoApi;
use Presentation\Validation\Validator;
use Preset\Application\Services\PresetRequestComposer;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Settings;
use Preset\Domain\ValueObjects\Template;
use Preset\Domain\ValueObjects\Title;
use Preset\Domain\ValueObjects\Type;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * #723: a source video the chosen model has no input for used to be dropped without a word (the
 * generation ran, and was billed, without it), and so did a raw `video` field. Both are now a 422
 * from POST /ai/videos, said before anything is reserved or read.
 *
 * The cards are the real ones, from config/registry/base.json.
 */
final class VideoApiSourceVideoTest extends TestCase
{
    private const KLING_V4 = 'kling/v4';
    private const SEEDANCE = 'bytedance/seedance-2.5';
    private const NO_VIDEO_INPUT = 'bytedance/seedance-2.0/text-to-video';

    public function testKlingV4WithALibraryVideoAndNoTargetIsRefusedNotDropped(): void
    {
        [$owner, , $workspace] = $this->actors();
        $error = $this->refused(
            $this->libraryVideo($workspace, $owner),
            $workspace,
            $owner,
            ['model' => self::KLING_V4, 'prompt' => 'edit it'],
        );

        self::assertSame('source_video_target', $error->param);
        self::assertStringContainsString('media:video', $error->getMessage());
        // It says where the video can go: the one video input Kling v4 has.
        self::assertStringContainsString('media:reference_videos', $error->getMessage());
    }

    /** @return iterable<string,array{string,string}> */
    public static function targetsThatNameNoVideoInput(): iterable
    {
        yield 'an input that is not there' => [self::KLING_V4, 'media:nope'];
        yield 'an image input of the model' => [self::KLING_V4, 'media:references'];
        yield 'the bare name of an image input' => [self::KLING_V4, 'references'];
        yield 'an audio input a video model does not have' => [self::SEEDANCE, 'media:audio'];
        yield 'a video input of another model' => [self::KLING_V4, 'media:video'];
        yield 'a Seedance reference name Seedance has not' => [self::SEEDANCE, 'media:references'];
    }

    /** @dataProvider targetsThatNameNoVideoInput */
    public function testATargetThatNamesNoVideoInputOfTheModelIsRefused(string $model, string $target): void
    {
        [$owner, , $workspace] = $this->actors();
        $error = $this->refused(
            $this->libraryVideo($workspace, $owner),
            $workspace,
            $owner,
            ['model' => $model, 'source_video_target' => $target],
        );

        self::assertSame('source_video_target', $error->param);
        self::assertStringContainsString($target, $error->getMessage());
    }

    public function testAModelWithNoVideoInputAtAllRefusesASourceVideo(): void
    {
        [$owner, , $workspace] = $this->actors();
        foreach ([[], ['source_video_target' => 'media:video']] as $extra) {
            $error = $this->refused(
                $this->libraryVideo($workspace, $owner),
                $workspace,
                $owner,
                ['model' => self::NO_VIDEO_INPUT] + $extra,
            );

            self::assertSame('source_video_target', $error->param);
            self::assertStringContainsString('no video input', $error->getMessage());
        }
    }

    /** @return iterable<string,array{string,string}> */
    public static function everyVideoInputOfEveryModel(): iterable
    {
        foreach (self::cards() as $card) {
            foreach (self::videoInputKeys($card) as $key) {
                yield $card['key'] . ' ' . $key => [$card['key'], $key];
            }
        }
    }

    /**
     * The Studio always sends `media:<key>` for a video input of the model's card; the API may name
     * the bare key too. Neither is refused, and the source video reaches the command.
     *
     * @dataProvider everyVideoInputOfEveryModel
     */
    public function testEveryVideoInputOfTheRealCardsStillTakesItsSourceVideo(string $model, string $key): void
    {
        [$owner, , $workspace] = $this->actors();
        $source = $this->libraryVideo($workspace, $owner);

        foreach (['media:' . $key, $key] as $target) {
            $cmd = $this->accepted($source, $workspace, $owner, ['model' => $model, 'source_video_target' => $target]);

            self::assertSame((string) $source->getId(), $cmd->params['source_video_id']);
            self::assertSame('https://cdn.test/source.mp4', $cmd->params['source_video_url']);
            self::assertSame($target, $cmd->params['source_video_target']);
        }
    }

    /** @return iterable<string,array{string}> */
    public static function modelsWithAVideoInputNamedVideo(): iterable
    {
        foreach (self::cards() as $card) {
            if (in_array('video', self::videoInputKeys($card), true)) {
                yield $card['key'] => [$card['key']];
            }
        }
    }

    /** @dataProvider modelsWithAVideoInputNamedVideo */
    public function testWithoutATargetTheVideoInputNamedVideoIsTheDefault(string $model): void
    {
        [$owner, , $workspace] = $this->actors();
        $source = $this->libraryVideo($workspace, $owner);

        $cmd = $this->accepted($source, $workspace, $owner, ['model' => $model]);

        self::assertSame('media:video', $cmd->params['source_video_target']);
        self::assertSame('https://cdn.test/source.mp4', $cmd->params['source_video_url']);
    }

    public function testARequestWithoutASourceVideoIsNotConcerned(): void
    {
        [$owner] = $this->actors();
        $cmd = $this->accepted(null, $owner->getCurrentWorkspace(), $owner, [
            'model' => self::KLING_V4,
            'source_video_target' => 'media:nope',
        ]);

        self::assertArrayNotHasKey('source_video_url', $cmd->params);
    }

    public function testAColleaguesPrivateVideoIsStillANotFoundWhateverTheTarget(): void
    {
        [$owner, $colleague, $workspace] = $this->actors();
        $private = $this->libraryVideo($workspace, $owner, Visibility::PRIVATE);

        foreach ([[], ['source_video_target' => 'media:nope']] as $extra) {
            $error = $this->notFound($private, $workspace, $colleague, ['model' => self::KLING_V4] + $extra);

            self::assertSame('source_video_id', $error->param);
        }
    }

    public function testAnotherWorkspacesVideoIsStillANotFoundWhateverTheTarget(): void
    {
        [$owner, , $workspace] = $this->actors();
        $video = $this->libraryVideo($workspace, $owner);
        $stranger = $this->user('stranger@example.test');

        foreach ([[], ['source_video_target' => 'media:nope']] as $extra) {
            $error = $this->notFound($video, $stranger->getCurrentWorkspace(), $stranger, ['model' => self::KLING_V4] + $extra);

            self::assertSame('source_video_id', $error->param);
        }
    }

    public function testAnItemThatIsNotAVideoIsStillANotFoundWhateverTheTarget(): void
    {
        [$owner, , $workspace] = $this->actors();
        $image = new ImageEntity($workspace, $owner, new Model('source-image'));

        $error = $this->notFound($image, $workspace, $owner, [
            'model' => self::KLING_V4,
            'source_video_target' => 'media:nope',
        ]);

        self::assertSame('source_video_id', $error->param);
    }

    /** @return iterable<string,array{array<string,mixed>,array<string,mixed>}> */
    public static function aRawVideoField(): iterable
    {
        yield 'a URL beside one Seedance image' => [
            ['model' => self::SEEDANCE, 'prompt' => 'go', 'video' => 'https://cdn.test/any.mp4'],
            [],
        ];
        yield 'a list' => [['model' => self::SEEDANCE, 'video' => ['https://cdn.test/any.mp4']], []];
        yield 'on a model whose input is called video' => [
            ['model' => 'fal-ai/topaz/upscale/video', 'video' => 'https://cdn.test/any.mp4'],
            [],
        ];
        // Kling v4 and Seedance 2.0 text-to-video have no input named video: only this refusal catches it.
        yield 'on a model with no video input' => [['model' => self::NO_VIDEO_INPUT, 'video' => 'https://cdn.test/any.mp4'], []];
        yield 'on Kling v4' => [['model' => self::KLING_V4, 'video' => 'https://cdn.test/any.mp4'], []];
        yield 'as an upload' => [['model' => self::SEEDANCE], ['video' => 'upload']];
        yield 'as an upload beside an empty field' => [['model' => self::SEEDANCE, 'video' => ''], ['video' => 'upload']];
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,string> $uploads
     * @dataProvider aRawVideoField
     */
    public function testARawVideoFieldIsRefusedBeforeAnythingIsReserved(array $payload, array $uploads): void
    {
        [$owner] = $this->actors();
        $request = $this->request($owner->getCurrentWorkspace(), $owner, $payload);
        if ($uploads !== []) {
            $request = $request->withUploadedFiles([
                'video' => (new UploadedFileFactory())->createUploadedFile(
                    (new StreamFactory())->createStream('bytes'),
                    5,
                    UPLOAD_ERR_OK,
                    'x.mp4',
                    'video/mp4',
                ),
            ]);
        }

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->expects(self::never())->method('ofId');

        try {
            $this->handler($dispatcher, $repository)->handle($request);
            self::fail('A raw video field must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('video', $error->param);
            self::assertStringContainsString('source_video_id', $error->getMessage());
        }
    }

    /** @return iterable<string,array{string,string}> */
    public static function textOnAMediaInput(): iterable
    {
        yield 'Seedance 2.5 reference_videos' => [self::SEEDANCE, 'reference_videos'];
        yield 'Seedance 2.5 media_reference_videos' => [self::SEEDANCE, 'media_reference_videos'];
        yield 'Seedance 2.5 media_video' => [self::SEEDANCE, 'media_video'];
        yield 'Kling v4 reference_videos' => [self::KLING_V4, 'reference_videos'];
        yield 'Kling v4 media_reference_videos' => [self::KLING_V4, 'media_reference_videos'];
        yield 'an image input, bare' => [self::KLING_V4, 'references'];
        yield 'an image input, media_' => [self::KLING_V4, 'media_references'];
        yield 'an image input of the swap model' => ['fal-ai/pixverse/swap', 'image'];
        yield 'an audio input of a lipsync model' => ['fal-ai/latentsync', 'audio'];
        yield 'an audio input, media_' => ['fal-ai/latentsync', 'media_audio'];
        yield 'MiniMax reference audios' => ['minimax/h3', 'reference_audios'];
        yield 'MiniMax reference images' => ['minimax/h3', 'media_reference_images'];
    }

    /** @dataProvider textOnAMediaInput */
    public function testTextOnAMediaInputOfTheCardIsRefusedNotDropped(string $model, string $key): void
    {
        foreach (['https://cdn.test/a.mp4', ['https://cdn.test/a.mp4', 'https://cdn.test/b.mp4']] as $value) {
            $error = $this->refusedBeforeAnyRead(['model' => $model, 'prompt' => 'p', $key => $value]);

            self::assertSame($key, $error->param);
            self::assertStringContainsString('“' . $key . '”', $error->getMessage());
            self::assertStringContainsString('media_', $error->getMessage());
        }
    }

    public function testAVideoInputIsToldTheLibraryRoadAndAnotherInputIsNot(): void
    {
        $video = $this->refusedBeforeAnyRead(['model' => self::KLING_V4, 'reference_videos' => 'https://cdn.test/a.mp4']);
        $image = $this->refusedBeforeAnyRead(['model' => self::KLING_V4, 'references' => 'https://cdn.test/a.png']);

        self::assertStringContainsString('source_video_id', $video->getMessage());
        self::assertStringContainsString('media_reference_videos[]', $video->getMessage());
        self::assertStringNotContainsString('source_video_id', $image->getMessage());
        self::assertStringContainsString('media_references[]', $image->getMessage());
    }

    public function testAFileUnderTheBareKeyOfAMediaInputIsRefusedToo(): void
    {
        // Only `media_<key>` is placed by the service: a file under `reference_videos` would be dropped.
        $error = $this->refusedBeforeAnyRead(
            ['model' => self::KLING_V4, 'prompt' => 'p'],
            ['reference_videos' => [$this->clip()]],
        );

        self::assertSame('reference_videos', $error->param);
    }

    public function testARealUploadInTheMediaKeyIsStillAccepted(): void
    {
        [$owner] = $this->actors();

        $cmd = $this->accepted(null, $owner->getCurrentWorkspace(), $owner, ['model' => self::KLING_V4, 'prompt' => 'p'], uploads: [
            'media_reference_videos' => [$this->clip()],
        ]);

        self::assertCount(1, $cmd->params['media_reference_videos']);
    }

    public function testAnUploadWithTextBesideItInTheMediaKeyIsRefused(): void
    {
        // A list of one real upload and one string: the string would be dropped.
        $error = $this->refusedBeforeAnyRead([
            'model' => self::KLING_V4,
            'media_reference_videos' => [$this->clip(), 'https://cdn.test/a.mp4'],
        ]);

        self::assertSame('media_reference_videos', $error->param);
    }

    /** @return iterable<string,array{mixed}> */
    public static function emptyValues(): iterable
    {
        yield 'empty string' => [''];
        yield 'empty list' => [[]];
        yield 'null' => [null];
    }

    /** @dataProvider emptyValues */
    public function testAnEmptyValueOnAMediaInputIsNotRefused(mixed $value): void
    {
        [$owner] = $this->actors();

        foreach (['reference_videos', 'media_reference_videos', 'references'] as $key) {
            $this->accepted(null, $owner->getCurrentWorkspace(), $owner, ['model' => self::KLING_V4, $key => $value]);
        }
    }

    public function testAKeyThatIsNoMediaInputOfTheCardIsNotRefused(): void
    {
        [$owner] = $this->actors();
        $workspace = $owner->getCurrentWorkspace();

        // Seedance 2.0 text-to-video has no media input at all: its own settings and the prompt go through.
        $this->accepted(null, $workspace, $owner, ['model' => self::NO_VIDEO_INPUT, 'prompt' => 'p', 'duration' => '5']);
        // `audio` is a setting of Wan 3.0 (not an input of its card, though one of lipsync cards).
        $cmd = $this->accepted(null, $workspace, $owner, ['model' => 'alibaba/wan-3.0', 'audio' => 'true']);
        self::assertSame('true', $cmd->params['audio']);
    }

    /** @return iterable<string,array{string,string}> */
    public static function nameOfAnInputTheCardHasNot(): iterable
    {
        yield 'text on the media_ name of another card' => ['fal-ai/kling-video/v3/standard', 'media_reference_videos'];
        yield 'text on the bare name of another card' => ['fal-ai/kling-video/v3/standard', 'reference_videos'];
        yield 'bare name, bracketed' => [self::NO_VIDEO_INPUT, 'reference_videos[]'];
        yield 'a media_ name no card has' => [self::KLING_V4, 'media_nothing'];
        yield 'the audio input of a card that only has a setting of that name' => ['alibaba/wan-3.0', 'media_audio'];
    }

    /** @dataProvider nameOfAnInputTheCardHasNot */
    public function testTextOnANameThatIsNoInputOfTheCardIsRefusedWithThatName(string $model, string $name): void
    {
        $error = $this->refusedBeforeAnyRead(['model' => $model, 'prompt' => 'p', $name => 'https://cdn.test/a.mp4']);

        self::assertSame($name, $error->param);
        self::assertStringContainsString('has no “' . $name . '” input', $error->getMessage());
    }

    /** @return iterable<string,array{string,string}> */
    public static function uploadOnAnInputTheCardHasNot(): iterable
    {
        yield 'reference videos on Topaz' => ['fal-ai/topaz/upscale/video', 'media_reference_videos'];
        yield 'bracketed' => ['fal-ai/topaz/upscale/video', 'media_reference_videos[]'];
        yield 'a video on a text-to-video model' => [self::NO_VIDEO_INPUT, 'media_video'];
        yield 'a video on Kling v4, which has reference_videos' => [self::KLING_V4, 'media_video'];
    }

    /** @dataProvider uploadOnAnInputTheCardHasNot */
    public function testARealUploadOnAnInputTheCardHasNotIsRefusedNotDropped(string $model, string $name): void
    {
        $error = $this->refusedBeforeAnyRead(['model' => $model, 'prompt' => 'p'], [$name => [$this->clip()]]);

        self::assertSame($name, $error->param);
        self::assertStringContainsString('has no “' . $name . '” input', $error->getMessage());
    }

    public function testAFileUnderTheBareNameOfAnotherCardsInputIsRefusedAndASettingOfTheCardIsNot(): void
    {
        $error = $this->refusedBeforeAnyRead(['model' => self::NO_VIDEO_INPUT], ['reference_videos' => [$this->clip()]]);
        self::assertSame('reference_videos', $error->param);

        // Wan 3.0's `audio` is one of its settings, whatever the lipsync cards call their input.
        [$owner] = $this->actors();
        $this->accepted(null, $owner->getCurrentWorkspace(), $owner, ['model' => 'alibaba/wan-3.0', 'audio' => 'true']);
    }

    public function testMoreFilesThanTheInputTakesAreRefusedNotCutOff(): void
    {
        // Topaz takes one video; the second used to be cut off after the request was paid for.
        $error = $this->refusedBeforeAnyRead(
            ['model' => 'fal-ai/topaz/upscale/video', 'prompt' => 'p', 'source_video_id' => ''],
            ['media_video' => [$this->clip(), $this->clip()]],
        );

        self::assertSame('media_video', $error->param);
        self::assertStringContainsString('at most 1 file', $error->getMessage());
        self::assertStringContainsString('2 were sent', $error->getMessage());
    }

    public function testFilesSentUnderTheTwoSpellingsOfOneInputAreCountedTogether(): void
    {
        $error = $this->refusedBeforeAnyRead(
            ['model' => 'fal-ai/topaz/upscale/video', 'source_video_id' => ''],
            ['media_video' => [$this->clip()], 'media_video[]' => [$this->clip()]],
        );

        self::assertStringContainsString('2 were sent', $error->getMessage());
    }

    public function testExactlyTheLimitIsAcceptedAndOneMoreIsNot(): void
    {
        [$owner] = $this->actors();
        $limit = self::inputLimit(self::KLING_V4, 'reference_videos');
        self::assertGreaterThan(1, $limit);

        $files = fn (int $count): array => array_fill(0, $count, $this->clip());
        $cmd = $this->accepted(null, $owner->getCurrentWorkspace(), $owner, ['model' => self::KLING_V4], uploads: [
            'media_reference_videos' => $files($limit),
        ]);
        self::assertCount($limit, $cmd->params['media_reference_videos']);

        $error = $this->refusedBeforeAnyRead(['model' => self::KLING_V4], ['media_reference_videos' => $files($limit + 1)]);
        self::assertSame('media_reference_videos', $error->param);
        self::assertStringContainsString('at most ' . $limit . ' file', $error->getMessage());
    }

    public function testASourceVideoAimedAtAnInputTakesOneOfItsPlaces(): void
    {
        [$owner, , $workspace] = $this->actors();
        $source = $this->libraryVideo($workspace, $owner);
        $limit = self::inputLimit('fal-ai/topaz/upscale/video', 'video');
        self::assertSame(1, $limit);

        // One place, taken by the library video: an uploaded file beside it would be cut off.
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        try {
            $this->handler($dispatcher, $this->repositoryReturning($source))->handle(
                $this->request($workspace, $owner, [
                    'model' => 'fal-ai/topaz/upscale/video',
                    'source_video_id' => (string) $source->getId(),
                ])->withUploadedFiles(['media_video' => [$this->clip()]])
            );
            self::fail('A source video and an upload on a one-place input must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('media_video', $error->param);
            self::assertStringContainsString('2 were sent', $error->getMessage());
        }
    }

    public function testOnThePresetRoadASourceVideoAimedAtAnInputTakesOneOfItsPlacesToo(): void
    {
        [$owner, , $workspace] = $this->actors();
        $source = $this->libraryVideo($workspace, $owner);

        // A locked Topaz preset: the model is known only after compose, so only the post-compose check
        // stands. The library video takes the one place of `video`; the upload beside it would be cut off.
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        try {
            $this->handler($dispatcher, $this->repositoryReturning($source), preset: $this->lockedPreset('fal-ai/topaz/upscale/video'))
                ->handle(
                    $this->request($workspace, $owner, [
                        'preset' => 'preset-id',
                        'source_video_id' => (string) $source->getId(),
                    ])->withUploadedFiles(['media_video' => [$this->clip()]])
                );
            self::fail('A source video and an upload on a one-place input must be refused on the preset road too.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('media_video', $error->param);
            self::assertStringContainsString('2 were sent', $error->getMessage());
        }

        // The upload alone fits the one place.
        $cmd = $this->accepted(null, $workspace, $owner, ['preset' => 'preset-id'], $this->lockedPreset('fal-ai/topaz/upscale/video'), [
            'media_video' => [$this->clip()],
        ]);
        self::assertCount(1, $cmd->params['media_video']);
    }

    public function testAStrangersSourceVideoIsANotFoundEvenBesideAnUploadAtTheLimit(): void
    {
        [$owner, , $workspace] = $this->actors();
        $video = $this->libraryVideo($workspace, $owner);
        $stranger = $this->user('stranger-limit@example.test');

        // The upload fills Topaz's one place; counted with the source's place it would be a 422 ("2 were sent"),
        // but the source is not the caller's: that is a 404, and what it would take is not said.
        $error = $this->notFound(
            $video,
            $stranger->getCurrentWorkspace(),
            $stranger,
            ['model' => 'fal-ai/topaz/upscale/video'],
            ['media_video' => [$this->clip()]],
        );

        self::assertSame('source_video_id', $error->param);
    }

    /** @return iterable<string,array{mixed}> */
    public static function settingValuesOnAnotherCardsInputName(): iterable
    {
        yield 'true' => ['true'];
        yield 'false' => ['false'];
        yield 'zero' => ['0'];
        yield 'one' => ['1'];
        yield 'a boolean' => [true];
        yield 'an integer' => [0];
        yield 'a plain word' => ['auto'];
    }

    /**
     * Wan 3.0's `audio` is a setting, and an API or MCP client may reuse it on another model: that was ignored
     * before and stays so. Only what could be a file is refused under a bare name of another card's input.
     *
     * @dataProvider settingValuesOnAnotherCardsInputName
     */
    public function testAPlainSettingValueOnAnotherCardsInputNameIsIgnoredAsBefore(mixed $value): void
    {
        [$owner] = $this->actors();

        $cmd = $this->accepted(null, $owner->getCurrentWorkspace(), $owner, [
            'model' => self::KLING_V4,
            'audio' => $value,
            'reference_images' => $value,
        ]);

        self::assertSame($value, $cmd->params['audio']);
    }

    /** @return iterable<string,array{mixed}> */
    public static function fileReferencesOnAnotherCardsInputName(): iterable
    {
        yield 'an https address' => ['https://cdn.test/a.mp3'];
        yield 'an http address' => ['http://cdn.test/a'];
        yield 'a data URI' => ['data:audio/mpeg;base64,AAAA'];
        yield 'a file name' => ['voice.wav'];
        yield 'a list holding an address' => [['true', 'https://cdn.test/a.mp3']];
    }

    /** @dataProvider fileReferencesOnAnotherCardsInputName */
    public function testAFileReferenceOnAnotherCardsInputNameIsRefused(mixed $value): void
    {
        $error = $this->refusedBeforeAnyRead(['model' => self::KLING_V4, 'audio' => $value]);

        self::assertSame('audio', $error->param);
        self::assertStringContainsString('has no “audio” input', $error->getMessage());
    }

    public function testTheMediaNamespaceStaysStrictForAPlainValue(): void
    {
        $error = $this->refusedBeforeAnyRead(['model' => self::KLING_V4, 'media_audio' => 'true']);

        self::assertSame('media_audio', $error->param);
    }

    private function libraryAudio(WorkspaceEntity $workspace, UserEntity $owner): \Ai\Domain\Entities\CompositionEntity
    {
        return new \Ai\Domain\Entities\CompositionEntity(
            $workspace,
            $owner,
            new Model('source-audio'),
            new \Ai\Domain\ValueObjects\Title('Voice'),
            new \Ai\Domain\ValueObjects\CompositionDetails(),
            new FileEntity(
                new Storage('external'),
                new ObjectKey('ws-a/u/voice.mp3'),
                new Url('https://cdn.test/voice.mp3'),
                new Size(10),
            ),
        );
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{0:?\Throwable,1:?GenerateVideoCommand}
     */
    private function withASourceVoice(
        \Ai\Domain\Entities\CompositionEntity $audio,
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $payload,
        ?PresetEntity $preset = null,
        bool $accepting = false,
    ): array {
        $sent = null;
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            function (GenerateVideoCommand $command) use (&$sent, $workspace, $user): VideoEntity {
                $sent = $command;

                return new VideoEntity($workspace, $user, $command->model);
            }
        );
        // The voice's file is not read: no URL is built from it before the refusal.
        $cdn = $this->createMock(CdnInterface::class);
        if (!$accepting) {
            $cdn->expects($preset === null ? self::never() : self::any())->method('getAdapterLookupKey');
            $cdn->expects(self::never())->method('getUrl');
        }

        try {
            $this->handler($dispatcher, $this->repositoryReturning($audio), $cdn, preset: $preset)->handle(
                $this->request($workspace, $user, $payload + ['source_audio_id' => (string) $audio->getId()])
            );
        } catch (\Throwable $error) {
            return [$error, $sent];
        }

        return [null, $sent];
    }

    public function testASourceVoiceOnAModelWithNoAudioInputIsRefusedNotDropped(): void
    {
        [$owner, , $workspace] = $this->actors();

        foreach ([[], ['source_audio_target' => 'media:audio']] as $extra) {
            [$error, $sent] = $this->withASourceVoice($this->libraryAudio($workspace, $owner), $workspace, $owner, ['model' => self::KLING_V4] + $extra);

            self::assertInstanceOf(UnprocessableEntityException::class, $error);
            self::assertSame('source_audio_target', $error->param);
            self::assertStringContainsString('no audio input', $error->getMessage());
            self::assertNull($sent);
        }
    }

    /** @return iterable<string,array{string,string}> */
    public static function targetsThatNameNoAudioInput(): iterable
    {
        yield 'a video input' => ['fal-ai/latentsync', 'media:video'];
        yield 'an input that is not there' => ['fal-ai/latentsync', 'media:nope'];
        yield 'a near miss' => ['fal-ai/latentsync', 'media:audio2'];
        yield 'MiniMax: the default is not its audio input' => ['minimax/h3', 'media:audio'];
    }

    /** @dataProvider targetsThatNameNoAudioInput */
    public function testASourceVoiceAimedAtNoAudioInputOfTheModelIsRefused(string $model, string $target): void
    {
        [$owner, , $workspace] = $this->actors();

        [$error, $sent] = $this->withASourceVoice(
            $this->libraryAudio($workspace, $owner),
            $workspace,
            $owner,
            ['model' => $model, 'source_audio_target' => $target],
        );

        self::assertInstanceOf(UnprocessableEntityException::class, $error);
        self::assertSame('source_audio_target', $error->param);
        self::assertStringContainsString($target, $error->getMessage());
        self::assertNull($sent);
    }

    /** @return iterable<string,array{string,string}> */
    public static function everyAudioInputOfEveryModel(): iterable
    {
        foreach (self::cards() as $card) {
            foreach ($card['config']['media_inputs'] ?? [] as $input) {
                foreach ((array) ($input['mime'] ?? []) as $mime) {
                    if (str_starts_with((string) $mime, 'audio/')) {
                        yield $card['key'] . ' ' . $input['key'] => [$card['key'], $input['key']];
                        break;
                    }
                }
            }
        }
    }

    /** @dataProvider everyAudioInputOfEveryModel */
    public function testEveryAudioInputOfTheRealCardsStillTakesItsSourceVoice(string $model, string $key): void
    {
        [$owner, , $workspace] = $this->actors();

        foreach (['media:' . $key, $key] as $target) {
            $audio = $this->libraryAudio($workspace, $owner);
            [$error, $sent] = $this->withASourceVoice($audio, $workspace, $owner, ['model' => $model, 'source_audio_target' => $target], null, true);

            self::assertNull($error, "$model $target");
            self::assertSame($target, $sent->params['source_audio_target']);
            self::assertSame('https://cdn.test/voice.mp3', $sent->params['source_audio_url']);
        }
    }

    public function testAStrangersSourceVoiceIsANotFoundWhateverTheTarget(): void
    {
        [$owner, , $workspace] = $this->actors();
        $stranger = $this->user('stranger-voice@example.test');

        [$error] = $this->withASourceVoice(
            $this->libraryAudio($workspace, $owner),
            $stranger->getCurrentWorkspace(),
            $stranger,
            ['model' => self::KLING_V4, 'source_audio_target' => 'media:nope'],
        );

        self::assertInstanceOf(NotFoundException::class, $error);
        self::assertSame('source_audio_id', $error->param);
    }

    public function testTheSourceVoiceIsCheckedAgainstTheComposedModelOnThePresetRoad(): void
    {
        [$owner, , $workspace] = $this->actors();

        // The preset locks Kling v4 (no audio input), the client named a lipsync model.
        [$error, $sent] = $this->withASourceVoice(
            $this->libraryAudio($workspace, $owner),
            $workspace,
            $owner,
            ['model' => 'fal-ai/latentsync', 'preset' => 'preset-id'],
            $this->lockedPreset(self::KLING_V4),
        );
        self::assertInstanceOf(UnprocessableEntityException::class, $error);
        self::assertSame('source_audio_target', $error->param);
        self::assertNull($sent);

        // The preset locks a lipsync model, the client named Kling v4: nothing to refuse.
        [$error, $sent] = $this->withASourceVoice(
            $this->libraryAudio($workspace, $owner),
            $workspace,
            $owner,
            ['model' => self::KLING_V4, 'preset' => 'preset-id'],
            $this->lockedPreset('fal-ai/latentsync'),
        );
        self::assertNull($error);
        self::assertSame('media:audio', $sent->params['source_audio_target']);
    }

    public function testAStrayVoiceTargetWithoutASourceVoiceIsIgnoredUnderAPreset(): void
    {
        [$owner, , $workspace] = $this->actors();

        $this->accepted(null, $workspace, $owner, [
            'preset' => 'preset-id',
            'source_audio_target' => 'media:nope',
        ], $this->lockedPreset(self::KLING_V4));
    }

    /** Audit (4th round): the voice's place is counted, as the video's is, on both roads. */
    public function testASourceVoiceTakesOneOfThePlacesOfItsAudioInput(): void
    {
        [$owner, , $workspace] = $this->actors();
        $limit = self::inputLimit('minimax/h3', 'reference_audios');
        self::assertGreaterThan(1, $limit);
        $voices = fn (int $count): array => ['media_reference_audios' => array_map(fn () => $this->clip(), range(1, $count))];

        foreach ([null, $this->lockedPreset('minimax/h3')] as $preset) {
            $payload = ['source_audio_target' => 'media:reference_audios']
                + ($preset === null ? ['model' => 'minimax/h3'] : ['preset' => 'preset-id']);
            $audio = $this->libraryAudio($workspace, $owner);
            $dispatcher = $this->createMock(Dispatcher::class);
            $dispatcher->expects(self::never())->method('dispatch');
            try {
                $this->handler($dispatcher, $this->repositoryReturning($audio), preset: $preset)->handle(
                    $this->request($workspace, $owner, $payload + ['source_audio_id' => (string) $audio->getId()])
                        ->withUploadedFiles($voices($limit))
                );
                self::fail('A source voice beside a full audio input must be refused, not cut off.');
            } catch (UnprocessableEntityException $error) {
                self::assertSame('media_reference_audios', $error->param);
                self::assertStringContainsString(($limit + 1) . ' were sent', $error->getMessage());
            }

            // One place left for the voice: accepted, every upload kept.
            $sent = null;
            $dispatcher = $this->createMock(Dispatcher::class);
            $dispatcher->expects(self::once())->method('dispatch')->willReturnCallback(
                function (GenerateVideoCommand $command) use (&$sent, $workspace, $owner): VideoEntity {
                    $sent = $command;

                    return new VideoEntity($workspace, $owner, $command->model);
                }
            );
            $this->handler($dispatcher, $this->repositoryReturning($audio), preset: $preset)->handle(
                $this->request($workspace, $owner, $payload + ['source_audio_id' => (string) $audio->getId()])
                    ->withUploadedFiles($voices($limit - 1))
            );
            self::assertCount($limit - 1, $sent->params['media_reference_audios']);
            self::assertSame('media:reference_audios', $sent->params['source_audio_target']);
        }
    }

    /** @return iterable<string,array{string}> */
    public static function fileNamesWithEachMediaExtension(): iterable
    {
        foreach (['mp4', 'mov', 'm4v', 'webm', 'gif', 'png', 'jpg', 'jpeg', 'webp', 'avif', 'mp3', 'wav', 'm4a', 'aac', 'ogg'] as $extension) {
            yield $extension => ['clip.' . $extension];
        }
        yield 'upper case' => ['FRAME.PNG'];
        yield 'trailing space' => ['voice.mp3 '];
    }

    /**
     * Audit (4th round): every extension the refusal claims, not only `.wav`.
     *
     * @dataProvider fileNamesWithEachMediaExtension
     */
    public function testAFileNameOnAnotherCardsInputNameIsRefusedWhateverItsMediaExtension(string $value): void
    {
        $error = $this->refusedBeforeAnyRead(['model' => self::KLING_V4, 'audio' => $value]);

        self::assertSame('audio', $error->param);
    }

    /** Audit (4th round): a plain value that merely contains a dot or a colon is a setting, not a file. */
    public function testAValueThatOnlyLooksLikeAFileHalfwayIsNotRefused(): void
    {
        [$owner] = $this->actors();

        foreach (['16:9', 'v1.5', 'mp4', 'clip.mp4.txt', 'https'] as $value) {
            $cmd = $this->accepted(null, $owner->getCurrentWorkspace(), $owner, ['model' => self::KLING_V4, 'audio' => $value]);
            self::assertSame($value, $cmd->params['audio']);
        }
    }

    /** @return iterable<string,array{array<string,mixed>,bool}> */
    public static function filesUnderASettingName(): iterable
    {
        yield 'an address' => [['audio' => 'https://cdn.test/voice.mp3'], false];
        yield 'a list of addresses' => [['audio' => ['https://cdn.test/voice.mp3']], false];
        yield 'a library id' => [['audio' => '0b8f2f1e-5a0e-4c7b-9d6c-1f2e3d4c5b6a'], false];
        yield 'an upload' => [['audio' => 'upload'], true];
        yield 'a bracketed upload' => [['audio[]' => 'upload'], true];
    }

    /**
     * Wan 3.0's `audio` takes 1 or 0 (VideoService keeps only a listed value): a voice there was billed away.
     *
     * @param array<string,mixed> $fields
     * @dataProvider filesUnderASettingName
     */
    public function testAFileUnderASettingNameIsRefusedNotDropped(array $fields, bool $upload): void
    {
        $uploads = $upload ? array_map(fn () => [$this->clip()], $fields) : [];
        $error = $this->refusedBeforeAnyRead(['model' => 'alibaba/wan-3.0'] + ($upload ? [] : $fields), $uploads);

        self::assertContains($error->param, ['audio', 'audio[]']);
        self::assertStringContainsString('is a setting', $error->getMessage());
        // Wan 3.0 takes voices on reference_audios: the message says where.
        self::assertStringContainsString('media_reference_audios[]', $error->getMessage());
    }

    public function testASettingTakesItsListedValuesAndNothingIsSaidAboutThem(): void
    {
        [$owner] = $this->actors();

        foreach ([1, 0, '1', '0', 'true', 'false', true] as $value) {
            $cmd = $this->accepted(null, $owner->getCurrentWorkspace(), $owner, ['model' => 'alibaba/wan-3.0', 'audio' => $value]);

            self::assertSame($value, $cmd->params['audio']);
        }
    }

    public function testAFileUnderASettingThatListsNoValueIsStillRefusedButTextIsNot(): void
    {
        [$owner] = $this->actors();
        $model = 'fal-ai/kling-video/v3/standard';

        // `voice_source_id` is free text: nothing to guess about what an address there means.
        $this->accepted(null, $owner->getCurrentWorkspace(), $owner, ['model' => $model, 'voice_source_id' => 'https://cdn.test/x.mp4']);

        $error = $this->refusedBeforeAnyRead(['model' => $model], ['voice_source_id' => [$this->clip()]]);
        self::assertSame('voice_source_id', $error->param);
        self::assertStringContainsString('is a setting', $error->getMessage());
    }

    /** @return iterable<string,array{string}> */
    public static function fileReferencesTheRuleMissedBefore(): iterable
    {
        yield 'an ftp address' => ['ftp://host/voice'];
        yield 'an s3 address' => ['s3://bucket/key'];
        yield 'a library id' => ['0b8f2f1e-5a0e-4c7b-9d6c-1f2e3d4c5b6a'];
        yield 'a library id in capitals' => ['0B8F2F1E-5A0E-4C7B-9D6C-1F2E3D4C5B6A'];
        foreach (['flac', 'opus', 'mkv', 'avi', 'mpeg', 'mpg', 'heic', 'bmp', 'tiff', 'tif', 'svg', 'oga', 'qt'] as $extension) {
            yield 'a .' . $extension . ' name' => ['voice.' . $extension];
        }
    }

    /** @dataProvider fileReferencesTheRuleMissedBefore */
    public function testWiderFileReferencesOnAnotherCardsInputNameAreRefused(string $value): void
    {
        $error = $this->refusedBeforeAnyRead(['model' => self::KLING_V4, 'audio' => $value]);

        self::assertSame('audio', $error->param);
    }

    /** What each mime the cards declare means as a file name: a name that ends so is a file reference. */
    private const EXTENSIONS_OF_MIMES = [
        'video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm', 'video/x-m4v' => 'm4v',
        'image/gif' => 'gif', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/avif' => 'avif',
        'audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav',
        'audio/m4a' => 'm4a', 'audio/aac' => 'aac', 'audio/ogg' => 'ogg',
    ];

    public function testEveryMimeTheCardsTakeIsAFileNameTheRuleRefuses(): void
    {
        $mimes = [];
        foreach (self::cards() as $card) {
            foreach ($card['config']['media_inputs'] ?? [] as $input) {
                foreach ((array) ($input['mime'] ?? []) as $mime) {
                    $mimes[$mime] = true;
                }
            }
        }

        // A mime a card takes that this table does not know: say what its file names end in, and widen the rule.
        self::assertSame([], array_values(array_diff(array_keys($mimes), array_keys(self::EXTENSIONS_OF_MIMES))));

        $method = new \ReflectionMethod(VideoApi::class, 'couldBeAFile');
        $method->setAccessible(true);
        $api = $this->handler($this->createStub(Dispatcher::class), $this->createStub(LibraryItemRepositoryInterface::class));
        foreach (array_unique(self::EXTENSIONS_OF_MIMES) as $extension) {
            self::assertTrue($method->invoke($api, 'voice.' . $extension), $extension);
        }
    }

    public function testNoSettingValueOfAnyRealCardLooksLikeAFile(): void
    {
        $method = new \ReflectionMethod(VideoApi::class, 'couldBeAFile');
        $method->setAccessible(true);
        $api = $this->handler($this->createStub(Dispatcher::class), $this->createStub(LibraryItemRepositoryInterface::class));

        $values = 0;
        foreach (self::cards() as $card) {
            foreach ([...($card['config']['params'] ?? []), ...($card['config']['json_params'] ?? [])] as $setting) {
                $candidates = array_column($setting['options'] ?? [], 'value');
                if (array_key_exists('default', $setting)) {
                    $candidates[] = $setting['default'];
                }
                foreach ($candidates as $value) {
                    $values++;
                    if (is_scalar($value)) {
                        self::assertFalse($method->invoke($api, is_bool($value) ? ($value ? 'true' : 'false') : (string) $value), $card['key'] . ' ' . $setting['key'] . ' ' . var_export($value, true));
                    }
                }
            }
        }

        self::assertGreaterThan(500, $values);
    }

    public function testAVoiceWithNoTargetOnWanAndMiniMaxIsRefusedNamingTheTargetThatWorks(): void
    {
        [$owner, , $workspace] = $this->actors();

        foreach (['alibaba/wan-3.0', 'alibaba/wan-3.0-prime', 'minimax/h3', 'minimax/h3-max'] as $model) {
            [$error] = $this->withASourceVoice($this->libraryAudio($workspace, $owner), $workspace, $owner, ['model' => $model]);

            self::assertInstanceOf(UnprocessableEntityException::class, $error, $model);
            self::assertSame('source_audio_target', $error->param);
            self::assertStringContainsString('media:reference_audios', $error->getMessage(), $model);
        }
    }

    /** Audit (4th round): the count with the source's place comes before a library frame's file is read. */
    public function testTheSourcePlaceIsCountedBeforeAnyLibraryFrameIsRead(): void
    {
        [$owner, , $workspace] = $this->actors();
        $video = $this->libraryVideo($workspace, $owner);
        $frame = new ImageEntity($workspace, $owner, new Model('frame'));
        $frame->setOutputFile(new \File\Domain\Entities\ImageFileEntity(
            new Storage('external'),
            new ObjectKey('ws-a/u/frame.png'),
            new Url('https://cdn.test/frame.png'),
            new Size(10),
            new \File\Domain\ValueObjects\Width(8),
            new \File\Domain\ValueObjects\Height(8),
            new \File\Domain\ValueObjects\BlurHash('LEHV6nWB2yk8pyo0adR*.7kCMdnj'),
        ));
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->method('ofId')->willReturnCallback(
            static fn ($id) => $id->getValue()->toString() === $video->getId()->getValue()->toString() ? $video : $frame
        );
        $files = $this->createMock(FileService::class);
        $files->expects(self::never())->method('getFileContents');
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        try {
            $this->handler($dispatcher, $repository, files: $files)->handle(
                $this->request($workspace, $owner, [
                    'model' => 'fal-ai/topaz/upscale/video',
                    'source_video_id' => (string) $video->getId(),
                    'frame_library_item_ids' => [(string) $frame->getId()],
                ])->withUploadedFiles(['media_video' => [$this->clip()]])
            );
            self::fail('The source video and the upload overflow the one place: a 422.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('media_video', $error->param);
        }
    }

    private static function inputLimit(string $model, string $key): int
    {
        foreach (self::cards() as $card) {
            foreach ($card['key'] === $model ? ($card['config']['media_inputs'] ?? []) : [] as $input) {
                if ($input['key'] === $key) {
                    return (int) ($input['limit'] ?? 1);
                }
            }
        }

        self::fail("No input $key on $model.");
    }

    public function testAPresetThatPinsTextOnAMediaInputIsRefused(): void
    {
        [$owner, , $workspace] = $this->actors();
        $preset = (new PresetEntity(Type::VIDEO_GENERATION, new Title('Pinned')))
            ->setModel(new Model(self::KLING_V4))
            ->setTemplate(new Template('a shot'))
            ->setSettings(new Settings(['params' => ['reference_videos' => 'https://cdn.test/a.mp4']]))
            ->setLocked(true);

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        try {
            $this->handler($dispatcher, $this->createMock(LibraryItemRepositoryInterface::class), preset: $preset)
                ->handle($this->request($workspace, $owner, ['preset' => 'preset-id']));
            self::fail('A preset pinning text on a media input must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('reference_videos', $error->param);
        }
    }

    public function testAnUploadOnAnInputTheComposedModelHasNotIsRefusedOnThePresetRoad(): void
    {
        [$owner, , $workspace] = $this->actors();

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = $this->handler(
            $dispatcher,
            $this->createMock(LibraryItemRepositoryInterface::class),
            preset: $this->lockedPreset('fal-ai/topaz/upscale/video'),
        );
        try {
            $handler->handle(
                $this->request($workspace, $owner, ['preset' => 'preset-id'])
                    ->withUploadedFiles(['media_reference_videos' => [$this->clip()]])
            );
            self::fail('An upload on an input the composed model has not must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('media_reference_videos', $error->param);
        }
    }

    public function testThePresetRoadChecksTheComposedModelNotTheOneTheClientNamed(): void
    {
        [$owner, , $workspace] = $this->actors();

        // The preset locks Kling v4: its `references` input refuses text, whatever model the client named.
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = $this->handler($dispatcher, $this->createMock(LibraryItemRepositoryInterface::class), preset: $this->lockedPreset(self::KLING_V4));
        try {
            $handler->handle($this->request($workspace, $owner, [
                'model' => self::NO_VIDEO_INPUT,
                'preset' => 'preset-id',
                'references' => 'https://cdn.test/a.png',
            ]));
            self::fail('Text on an input of the composed model must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('references', $error->param);
        }

        // The preset locks a model without that input, the client named Kling v4 (which has it): the
        // composed model has none, so it is refused as a name that is no input of the model.
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        try {
            $this->handler($dispatcher, $this->createMock(LibraryItemRepositoryInterface::class), preset: $this->lockedPreset(self::NO_VIDEO_INPUT))
                ->handle($this->request($workspace, $owner, [
                    'model' => self::KLING_V4,
                    'preset' => 'preset-id',
                    'references' => 'https://cdn.test/a.png',
                ]));
            self::fail('Text on a name the composed model has no input for must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('references', $error->param);
            self::assertStringContainsString('has no “references” input', $error->getMessage());
        }
    }

    /** @return iterable<string,array{string}> */
    public static function bracketSpellings(): iterable
    {
        // A JSON body keeps `[]` in the key: the handler copies it as is, and the service never reads it.
        yield 'bare key with brackets' => ['reference_videos[]'];
        yield 'media key with brackets' => ['media_reference_videos[]'];
    }

    /** @dataProvider bracketSpellings */
    public function testTextUnderABracketedNameOfAMediaInputIsRefusedWithThatName(string $name): void
    {
        $error = $this->refusedBeforeAnyRead(['model' => self::KLING_V4, 'prompt' => 'p', $name => 'https://cdn.test/a.mp4']);

        self::assertSame($name, $error->param);
        self::assertStringContainsString('“' . $name . '”', $error->getMessage());
    }

    public function testAFileUnderTheBareKeyIsRefusedOnThePresetRoadToo(): void
    {
        [$owner, , $workspace] = $this->actors();

        // The pre-check is skipped under a preset; only the post-compose check over the uploads stands.
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = $this->handler($dispatcher, $this->createMock(LibraryItemRepositoryInterface::class), preset: $this->lockedPreset(self::KLING_V4));

        try {
            $handler->handle(
                $this->request($workspace, $owner, ['preset' => 'preset-id', 'prompt' => 'p'])
                    ->withUploadedFiles(['reference_videos' => [$this->clip()]])
            );
            self::fail('A file under the bare key of an input of the composed model must be refused.');
        } catch (UnprocessableEntityException $error) {
            self::assertSame('reference_videos', $error->param);
        }
    }

    public function testAnEmptyVideoFieldIsNotARawVideo(): void
    {
        [$owner] = $this->actors();

        $cmd = $this->accepted(null, $owner->getCurrentWorkspace(), $owner, ['model' => self::SEEDANCE, 'video' => '']);

        self::assertArrayNotHasKey('source_video_url', $cmd->params);
    }

    public function testALockedPresetsModelDecidesWhetherItTakesTheSourceVideo(): void
    {
        [$owner, , $workspace] = $this->actors();
        $source = $this->libraryVideo($workspace, $owner);

        // The preset's model is Kling v4: no `video` input, so the default target is refused,
        // whatever model the client named beside it.
        $error = $this->refused($source, $workspace, $owner, [
            'model' => self::SEEDANCE,
            'preset' => 'preset-id',
        ], $this->lockedPreset(self::KLING_V4));
        self::assertSame('source_video_target', $error->param);

        // The preset's model is Seedance 2.5, which has one: a client naming Kling v4 is not refused.
        $cmd = $this->accepted($source, $workspace, $owner, [
            'model' => self::KLING_V4,
            'preset' => 'preset-id',
        ], $this->lockedPreset(self::SEEDANCE));
        self::assertSame(self::SEEDANCE, $cmd->model->value);
        self::assertSame('https://cdn.test/source.mp4', $cmd->params['source_video_url']);
    }

    /**
     * The Studio's own rule for which inputs of a card take a source video (video.js isSourceVideoInput) is
     * checked against this same file in tests/js/video-source-inputs.test.js: a target it sends must be one
     * the handler accepts. This side keeps the file true to the handler, over every input of every card.
     */
    public function testTheSharedFixtureListsExactlyTheVideoInputsTheHandlerAccepts(): void
    {
        [$owner, , $workspace] = $this->actors();
        $source = $this->libraryVideo($workspace, $owner);

        $accepted = [];
        foreach (self::cards() as $card) {
            foreach ($card['config']['media_inputs'] ?? [] as $input) {
                $key = (string) $input['key'];
                if ($this->handlerAccepts($source, $workspace, $owner, $card['key'], 'media:' . $key)) {
                    $accepted[$card['key']][] = $key;
                }
            }
        }
        ksort($accepted);

        $fixture = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/video-source-inputs.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        self::assertSame($fixture, $accepted, 'A card changed: update tests/Fixtures/video-source-inputs.json.');
    }

    /** The same for the source voice: tests/js/video-source-inputs.test.js reads this file for the Studio's side. */
    public function testTheAudioFixtureListsExactlyTheAudioInputsTheHandlerAccepts(): void
    {
        [$owner, , $workspace] = $this->actors();

        $accepted = [];
        foreach (self::cards() as $card) {
            foreach ($card['config']['media_inputs'] ?? [] as $input) {
                $key = (string) $input['key'];
                [$error] = $this->withASourceVoice(
                    $this->libraryAudio($workspace, $owner),
                    $workspace,
                    $owner,
                    ['model' => $card['key'], 'source_audio_target' => 'media:' . $key],
                    null,
                    true,
                );
                if ($error === null) {
                    $accepted[$card['key']][] = $key;
                }
            }
        }
        ksort($accepted);

        $fixture = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/audio-source-inputs.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        self::assertSame($fixture, $accepted, 'A card changed: update tests/Fixtures/audio-source-inputs.json.');
    }

    private function handlerAccepts(VideoEntity $source, WorkspaceEntity $workspace, UserEntity $user, string $model, string $target): bool
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static fn (GenerateVideoCommand $command): VideoEntity => new VideoEntity($workspace, $user, $command->model)
        );

        try {
            $this->handler($dispatcher, $this->repositoryReturning($source))->handle($this->request($workspace, $user, [
                'model' => $model,
                'source_video_id' => (string) $source->getId(),
                'source_video_target' => $target,
            ]));
        } catch (UnprocessableEntityException $error) {
            self::assertSame('source_video_target', $error->param);

            return false;
        }

        return true;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function refused(
        VideoEntity $source,
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $payload,
        ?PresetEntity $preset = null,
    ): UnprocessableEntityException {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        // The output file is not looked at before the target is: no URL is built from it. A locked
        // preset names its model only after that, so its refusal comes once the URL is built.
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects($preset === null ? self::never() : self::any())->method('getAdapterLookupKey');
        $cdn->expects(self::never())->method('getUrl');
        $files = $this->createMock(FileService::class);
        $files->expects(self::never())->method('getFileContents');

        $handler = $this->handler($dispatcher, $this->repositoryReturning($source), $cdn, $files, $preset);

        try {
            $handler->handle($this->request($workspace, $user, $payload + ['source_video_id' => (string) $source->getId()]));
        } catch (UnprocessableEntityException $error) {
            return $error;
        }

        self::fail('The request must be refused with a 422.');
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function notFound(
        \Ai\Domain\Entities\AbstractLibraryItemEntity $source,
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $payload,
        array $uploads = [],
    ): NotFoundException {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = $this->handler($dispatcher, $this->repositoryReturning($source));

        try {
            $handler->handle(
                $this->request($workspace, $user, $payload + ['source_video_id' => (string) $source->getId()])
                    ->withUploadedFiles($uploads)
            );
        } catch (NotFoundException $error) {
            return $error;
        }

        self::fail('The request must be a 404.');
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function accepted(
        ?VideoEntity $source,
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $payload,
        ?PresetEntity $preset = null,
        array $uploads = [],
    ): GenerateVideoCommand {
        $sent = [];
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->willReturnCallback(
            function (GenerateVideoCommand $command) use (&$sent, $workspace, $user): VideoEntity {
                $sent[] = $command;

                return new VideoEntity($workspace, $user, $command->model);
            }
        );
        $repository = $source === null
            ? $this->createMock(LibraryItemRepositoryInterface::class)
            : $this->repositoryReturning($source);

        $handler = $this->handler($dispatcher, $repository, preset: $preset);
        if ($source !== null) {
            $payload += ['source_video_id' => (string) $source->getId()];
        }
        $handler->handle($this->request($workspace, $user, $payload)->withUploadedFiles($uploads));

        self::assertCount(1, $sent, 'the command reaches the dispatcher');

        return $sent[0];
    }

    /**
     * Refused with a 422 before any library item is read and before anything is dispatched.
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $uploads
     */
    private function refusedBeforeAnyRead(array $payload, array $uploads = []): UnprocessableEntityException
    {
        [$owner] = $this->actors();
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->expects(self::never())->method('ofId');

        try {
            $this->handler($dispatcher, $repository)->handle(
                $this->request($owner->getCurrentWorkspace(), $owner, $payload + [
                    'source_video_id' => '0b8f2f1e-5a0e-4c7b-9d6c-1f2e3d4c5b6a',
                    'frame_library_item_ids' => ['5d2c3b4a-1e0f-4a9b-8c7d-6e5f4a3b2c1d'],
                ])->withUploadedFiles($uploads)
            );
        } catch (UnprocessableEntityException $error) {
            return $error;
        }

        self::fail('The request must be refused with a 422.');
    }

    private function clip(): \Psr\Http\Message\UploadedFileInterface
    {
        return (new UploadedFileFactory())->createUploadedFile(
            (new StreamFactory())->createStream('bytes'),
            5,
            UPLOAD_ERR_OK,
            'x.mp4',
            'video/mp4',
        );
    }

    private function handler(
        Dispatcher $dispatcher,
        LibraryItemRepositoryInterface $repository,
        ?CdnInterface $cdn = null,
        ?FileService $files = null,
        ?PresetEntity $preset = null,
    ): VideoApi {
        $validator = $this->createMock(Validator::class);
        $validator->method('validateRequest');

        $presets = $this->createStub(PresetAccessControl::class);
        if ($preset !== null) {
            $presets->method('denyUnlessPlanGrants')->willReturn($preset);
        }

        return new VideoApi(
            $validator,
            $dispatcher,
            $repository,
            $cdn ?? $this->createStub(CdnInterface::class),
            new LibraryItemAccessControl($this->createStub(Dispatcher::class), new LibraryItemReadPolicy()),
            $files ?? $this->createStub(FileService::class),
            new StreamFactory(),
            new UploadedFileFactory(),
            $presets,
            new PresetRequestComposer(),
            null,
            null,
            $this->registry(),
        );
    }

    /** The real cards of config/registry/base.json, behind the registry the handler reads. */
    private function registry(): ModelRegistry
    {
        $directory = self::registryData()['directory'];
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetExists')->willReturn(true);
        $registry->method('offsetGet')->willReturnCallback(static fn (mixed $key): mixed => $key === 'directory' ? $directory : null);

        return $registry;
    }

    /** @return array<string,mixed> */
    private static function registryData(): array
    {
        return json_decode(
            (string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    /** @return list<array<string,mixed>> */
    private static function cards(): array
    {
        $cards = [];
        foreach (self::registryData()['directory'] as $service) {
            foreach ($service['models'] ?? [] as $card) {
                if (($card['type'] ?? null) === 'video') {
                    $cards[] = $card;
                }
            }
        }

        return $cards;
    }

    /**
     * @param array<string,mixed> $card
     * @return list<string>
     */
    private static function videoInputKeys(array $card): array
    {
        $keys = [];
        foreach ($card['config']['media_inputs'] ?? [] as $input) {
            $takesVideo = false;
            foreach ((array) ($input['mime'] ?? []) as $mime) {
                $takesVideo = $takesVideo || str_starts_with((string) $mime, 'video/');
            }
            if ($takesVideo) {
                $keys[] = (string) $input['key'];
            }
        }

        return $keys;
    }

    private function lockedPreset(string $model): PresetEntity
    {
        return (new PresetEntity(Type::VIDEO_GENERATION, new Title('Locked')))
            ->setModel(new Model($model))
            ->setTemplate(new Template('a shot'))
            ->setSettings(new Settings([]))
            ->setLocked(true);
    }

    private function repositoryReturning(\Ai\Domain\Entities\AbstractLibraryItemEntity $source): LibraryItemRepositoryInterface&MockObject
    {
        $repository = $this->createMock(LibraryItemRepositoryInterface::class);
        $repository->method('ofId')->willReturn($source);

        return $repository;
    }

    private function libraryVideo(
        WorkspaceEntity $workspace,
        UserEntity $owner,
        Visibility $visibility = Visibility::WORKSPACE,
    ): VideoEntity {
        $video = new VideoEntity($workspace, $owner, new Model('source-video'), visibility: $visibility);
        $video->setOutputFile(new FileEntity(
            new Storage('external'),
            new ObjectKey('ws-a/u/source.mp4'),
            new Url('https://cdn.test/source.mp4'),
            new Size(10),
        ));

        return $video;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function request(WorkspaceEntity $workspace, UserEntity $user, array $payload): ServerRequest
    {
        return (new ServerRequest())
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withParsedBody($payload);
    }

    /** @return array{UserEntity,UserEntity,WorkspaceEntity} */
    private function actors(): array
    {
        $owner = $this->user('video-owner@example.test');
        $workspace = $owner->getCurrentWorkspace();
        $colleague = $this->user('video-colleague@example.test');
        $workspace->addUser($colleague);
        $colleague->setCurrentWorkspace($workspace);

        return [$owner, $colleague, $workspace];
    }

    private function user(string $email): UserEntity
    {
        return new UserEntity(new Email($email), new FirstName('Video'), new LastName('Tester'));
    }
}
