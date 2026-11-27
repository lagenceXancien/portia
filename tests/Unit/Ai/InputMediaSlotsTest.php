<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\InputMediaStore;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Helpers\ImageUploadHelper;
use Tests\Support\Fixtures;

/**
 * 27/10: Remix gave back only the main references. Every picture a generation
 * was made from is now kept, each with the zone it came in.
 *
 * 02/11: the reference videos and sounds of a media zone (Seedance reference
 * videos, Kling, MiniMax H3) were never kept, so Remix lost them.
 */
final class InputMediaSlotsTest extends TestCase
{
    /** @var array<string, string> what reached the CDN, by object key */
    private array $written = [];

    public function testEveryReferencePictureIsKeptWithItsZone(): void
    {
        $files = $this->store()->storeAll([
            'prompt' => 'A bottle on black sand',
            'images' => [$this->png('main.png')],
            'media_style_reference' => [$this->png('style.png')],
            'aspect_ratio' => '1:1',
        ], ...$this->owner());

        self::assertCount(2, $files);
        self::assertSame(['images', 'media_style_reference'], array_map(fn ($file) => $file->getMeta('slot'), $files));
        self::assertSame('style.png', $files[1]->getMeta('name'));
    }

    /** 02/11, A2: Remix puts the references back in the order they were sent. */
    public function testEveryFileKeptIsNumberedInTheOrderReceivedWhateverItsZone(): void
    {
        $files = $this->store()->storeAll([
            'media_style_reference' => [$this->png('style.png')],
            'images' => [
                $this->png('first.png'),
                $this->upload('not a picture', 'broken.png', 'image/png'),
                $this->png('second.png'),
            ],
            'frames' => [$this->png('frame.png')],
        ], ...$this->owner());

        self::assertSame(
            ['style.png' => 0, 'first.png' => 1, 'second.png' => 2, 'frame.png' => 3],
            array_combine(
                array_map(fn ($file) => $file->getMeta('name'), $files),
                array_map(fn ($file) => $file->getMeta('position'), $files),
            ),
        );
    }

    public function testReferenceVideosAndSoundsOfAMediaZoneAreKeptWithTheirZone(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $mp4 = $this->mp4();
        $wav = $this->wav();

        $files = $this->store()->storeAll([
            'frames' => [$this->png('first.png')],
            'media_reference_videos' => [$this->upload($mp4, 'take.mp4', 'video/mp4')],
            'media_reference_audios' => [$this->upload($wav, 'voice.wav', 'audio/wav')],
        ], $workspace, $user);

        self::assertCount(3, $files);
        self::assertSame(
            ['frames', 'media_reference_videos', 'media_reference_audios'],
            array_map(fn ($file) => $file->getMeta('slot'), $files)
        );
        self::assertInstanceOf(ImageFileEntity::class, $files[0]);
        self::assertInstanceOf(FileEntity::class, $files[1]);
        self::assertInstanceOf(FileEntity::class, $files[2]);
        self::assertSame(['take.mp4', 'video/mp4'], [$files[1]->getMeta('name'), $files[1]->getMeta('mime')]);
        self::assertSame(['voice.wav', 'audio/wav'], [$files[2]->getMeta('name'), $files[2]->getMeta('mime')]);
        self::assertSame('mp4', $files[1]->getExtension());
        self::assertSame('wav', $files[2]->getExtension());
        self::assertSame(strlen($mp4), $files[1]->getSize()->value);

        // The very bytes, and the upload still readable by the provider.
        self::assertSame($mp4, $this->written[$files[1]->getObjectKey()->value]);
        self::assertSame($wav, $this->written[$files[2]->getObjectKey()->value]);
    }

    public function testTheProviderStillReadsTheUploadAfterItIsKept(): void
    {
        $video = $this->upload($this->mp4(), 'take.mp4', 'video/mp4');

        $this->store()->storeAll(['media_reference_videos' => [$video]], ...$this->owner());

        self::assertSame($this->mp4(), $video->getStream()->getContents());
    }

    public function testAVideoOutsideAMediaZoneIsNotKept(): void
    {
        $files = $this->store()->storeAll([
            'images' => [$this->upload($this->mp4(), 'take.mp4', 'video/mp4')],
            'frames' => [$this->upload($this->mp4(), 'frame.mp4', 'video/mp4')],
        ], ...$this->owner());

        self::assertSame([], $files);
        self::assertSame([], $this->written);
    }

    public function testTheTypeIsReadFromTheBytesNotFromTheClient(): void
    {
        $files = $this->store()->storeAll([
            'media_reference_videos' => [$this->upload("%PDF-1.4\n" . str_repeat('x', 64), 'take.mp4', 'video/mp4')],
        ], ...$this->owner());

        self::assertSame([], $files);
        self::assertSame([], $this->written);
    }

    public function testASoundPastTheUploadLimitIsNotKept(): void
    {
        // Declared small, actually past fal's 50 MB for a sound.
        $big = $this->wav() . str_repeat("\0", 50 * 1024 * 1024);
        $declared = $this->upload($big, 'long.wav', 'audio/wav', 1024);
        $honest = $this->upload($big, 'long.wav', 'audio/wav');

        $files = $this->store()->storeAll([
            'media_reference_audios' => [$declared, $honest],
        ], ...$this->owner());

        self::assertSame([], $files);
    }

    public function testAVideoDeclaredPastTheUploadLimitIsNotRead(): void
    {
        // The upload says more than fal's 128 MB for a video: refused unread.
        $files = $this->store()->storeAll([
            'media_reference_videos' => [$this->upload($this->mp4(), 'take.mp4', 'video/mp4', 128 * 1024 * 1024 + 1)],
        ], ...$this->owner());

        self::assertSame([], $files);
        self::assertSame([], $this->written);
    }

    public function testTheSizeKeptIsTheOneCopiedNotTheOneDeclared(): void
    {
        $mp4 = $this->mp4();

        $files = $this->store()->storeAll([
            'media_reference_videos' => [$this->upload($mp4, 'take.mp4', 'video/mp4', 3)],
        ], ...$this->owner());

        self::assertCount(1, $files);
        self::assertSame(strlen($mp4), $files[0]->getSize()->value);
    }

    public function testASoundJustUnderTheLimitIsKept(): void
    {
        $wav = $this->wav();
        $sound = $wav . str_repeat("\0", 50 * 1024 * 1024 - strlen($wav));

        $files = $this->store()->storeAll([
            'media_reference_audios' => [$this->upload($sound, 'long.wav', 'audio/wav')],
        ], ...$this->owner());

        self::assertCount(1, $files);
        self::assertSame(50 * 1024 * 1024, $files[0]->getSize()->value);
    }

    /** @return array{0: \Workspace\Domain\Entities\WorkspaceEntity, 1: \User\Domain\Entities\UserEntity} */
    private function owner(): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        return [$workspace, $user];
    }

    private function store(): InputMediaStore
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')
            ->willReturnCallback(fn (string $ext) => 'uploads/' . uniqid('', true) . '.' . $ext);
        $cdn->method('getUrl')->willReturnCallback(fn (string $key) => 'https://cdn.test/' . $key);
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $cdn->method('write')->willReturnCallback(function (string $key, string $contents): void {
            $this->written[$key] = $contents;
        });
        $cdn->method('writeStream')->willReturnCallback(function (string $key, $stream): void {
            $this->written[$key] = (string) stream_get_contents($stream);
        });

        return new InputMediaStore($cdn, new ImageUploadHelper());
    }

    private function upload(string $contents, string $name, string $type, ?int $size = null): UploadedFile
    {
        return new UploadedFile(
            (new StreamFactory())->createStream($contents),
            $size ?? strlen($contents),
            UPLOAD_ERR_OK,
            $name,
            $type,
        );
    }

    private function mp4(): string
    {
        return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 64);
    }

    private function wav(): string
    {
        return 'RIFF' . pack('V', 36) . 'WAVEfmt '
            . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16)
            . 'data' . pack('V', 0);
    }

    private function png(string $name): UploadedFile
    {
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($image);
        $contents = (string) ob_get_clean();

        return $this->upload($contents, $name, 'image/png');
    }
}
