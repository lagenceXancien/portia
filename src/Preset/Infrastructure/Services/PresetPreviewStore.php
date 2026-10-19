<?php

declare(strict_types=1);

namespace Preset\Infrastructure\Services;

use File\Domain\Entities\AbstractFileEntity;
use File\Domain\Entities\FileEntity;
use File\Domain\Entities\ImageFileEntity;
use File\Domain\ValueObjects\Height;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Domain\ValueObjects\Width;
use File\Infrastructure\BlurhashGenerator;
use InvalidArgumentException;
use League\Flysystem\Visibility;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Throwable;

/**
 * Stores the artwork on a template card.
 *
 * Separate from InputMediaStore, which it otherwise resembles, for two
 * reasons: these objects belong to no workspace, and the hover slot takes
 * video, which that store deliberately refuses.
 *
 * Everything written here is public. A template card is shown to every user
 * of the installation before they have chosen anything, so a signed URL that
 * expires would be the wrong shape entirely.
 */
final class PresetPreviewStore
{
    /** The still on the card. */
    private const STILL_MIME = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];

    /** The motion preview swapped in on hover. */
    private const MOTION_MIME = [
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
    ];

    public function __construct(
        private CdnInterface $cdn
    ) {
    }

    /**
     * @throws InvalidArgumentException on an unsupported or undecodable file
     */
    public function storeStill(UploadedFileInterface $file): ImageFileEntity
    {
        return $this->storeStillContents(
            $this->read($file),
            (string) $file->getClientFilename()
        );
    }

    /**
     * The same, from bytes already in hand -- what the seed importer has,
     * reading artwork off disk rather than out of a request.
     *
     * @throws InvalidArgumentException
     */
    public function storeStillContents(
        string $contents,
        string $name = ''
    ): ImageFileEntity {
        $ext = $this->accept($contents, self::STILL_MIME);

        return $this->storeImage($contents, $ext, $name);
    }

    /**
     * @throws InvalidArgumentException on an unsupported file type
     */
    public function storeMotion(UploadedFileInterface $file): AbstractFileEntity
    {
        return $this->storeMotionContents(
            $this->read($file),
            (string) $file->getClientFilename()
        );
    }

    /**
     * @throws InvalidArgumentException
     */
    public function storeMotionContents(
        string $contents,
        string $name = ''
    ): AbstractFileEntity {
        $ext = $this->accept($contents, self::MOTION_MIME);

        // An animated image is still an image: keeping it as one means the
        // card can render it in an <img> and skip the video element.
        if (in_array($ext, ['gif', 'webp'], true)) {
            return $this->storeImage($contents, $ext, $name);
        }

        [$key, $url] = $this->write($contents, $ext);

        $entity = new FileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($key),
            new Url($url),
            new Size(strlen($contents)),
        );

        $this->describe($entity, $name, $ext);

        return $entity;
    }

    /** Best effort: a leftover object beats a card pointing at nothing. */
    public function discard(?AbstractFileEntity $file): void
    {
        if (!$file) {
            return;
        }

        try {
            $this->cdn->delete($file->getObjectKey()->value);
        } catch (Throwable) {
            // Ignored on purpose.
        }
    }

    /**
     * @throws InvalidArgumentException when the bytes will not decode
     */
    private function storeImage(
        string $contents,
        string $ext,
        string $name
    ): ImageFileEntity {
        // An animated GIF or WebP decodes to its first frame, which is exactly
        // the dimensions and blurhash the card wants.
        $image = @imagecreatefromstring($contents);

        if ($image === false) {
            throw new InvalidArgumentException('The image could not be read');
        }

        $width = imagesx($image);
        $height = imagesy($image);

        [$key, $url] = $this->write($contents, $ext);

        $entity = new ImageFileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($key),
            new Url($url),
            new Size(strlen($contents)),
            new Width($width),
            new Height($height),
            BlurhashGenerator::generateBlurHash($image, $width, $height),
        );

        $this->describe($entity, $name, $ext);

        return $entity;
    }

    /**
     * @param array<string,string> $allowed mime => extension
     * @return string the resolved extension
     * @throws InvalidArgumentException
     */
    private function accept(string $contents, array $allowed): string
    {
        // Sniffed, not trusted: the client's Content-Type is whatever it felt
        // like sending.
        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            throw new InvalidArgumentException('Unable to inspect the file');
        }

        $mime = finfo_buffer($finfo, $contents);
        finfo_close($finfo);

        if (!is_string($mime) || !isset($allowed[$mime])) {
            throw new InvalidArgumentException(
                'Unsupported file type: ' . (is_string($mime) ? $mime : 'unknown')
            );
        }

        return $allowed[$mime];
    }

    /** @return array{0: string, 1: string} object key and URL */
    private function write(string $contents, string $ext): array
    {
        $key = $this->cdn->generatePath($ext);
        $this->cdn->write($key, $contents, ['visibility' => Visibility::PUBLIC]);

        return [$key, $this->cdn->getUrl($key)];
    }

    private function describe(
        AbstractFileEntity $entity,
        string $name,
        string $ext
    ): void {
        $entity->addMeta('name', $name);
        $entity->addMeta('ext', $ext);
    }

    /** Rewind on both sides: the stream may have been read already. */
    private function read(UploadedFileInterface $file): string
    {
        $stream = $file->getStream();
        $this->rewind($stream);
        $contents = $stream->getContents();
        $this->rewind($stream);

        return $contents;
    }

    private function rewind(StreamInterface $stream): void
    {
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
    }
}
