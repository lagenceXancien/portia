<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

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
use finfo;
use InvalidArgumentException;
use League\Flysystem\Visibility;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Helpers\ImageUploadHelper;
use Throwable;
use User\Domain\Entities\UserEntity;
use WeakMap;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Puts the media a user submitted with a generation request on the CDN and
 * hands back a file entity for it.
 *
 * Two callers, one upload. The command handlers call this to keep a durable
 * record of the inputs; several provider services call it because their API
 * wants a URL rather than bytes. The WeakMap below means the second caller
 * reuses the first one's object instead of writing the same image twice --
 * the container hands both of them the same store instance.
 */
final class InputMediaStore
{
    /**
     * Providers reach these models over a URL, so the bytes must be readable
     * by them. SVG is deliberately absent: ImageUploadHelper allows it for
     * admin logo uploads, but it is a script-bearing format served from our
     * own origin and no image or video model takes one.
     */
    private const ALLOWED_MIME = [
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/webp',
        'image/gif',
    ];

    /**
     * The videos and sounds a model takes as a reference (Seedance reference
     * videos, Kling, MiniMax H3), only ever in a `media_<key>` zone: the
     * types and sizes fal's VideoService itself accepts for an upload.
     *
     * @var array<string, array{string, int}>
     */
    private const MEDIA_POLICY = [
        'audio/aac' => ['aac', 50 * 1024 * 1024],
        'audio/flac' => ['flac', 50 * 1024 * 1024],
        'audio/mpeg' => ['mp3', 50 * 1024 * 1024],
        'audio/mp4' => ['m4a', 50 * 1024 * 1024],
        'audio/ogg' => ['ogg', 50 * 1024 * 1024],
        'audio/wav' => ['wav', 50 * 1024 * 1024],
        'audio/webm' => ['webm', 50 * 1024 * 1024],
        'video/mp4' => ['mp4', 128 * 1024 * 1024],
        'video/quicktime' => ['mov', 128 * 1024 * 1024],
        'video/webm' => ['webm', 128 * 1024 * 1024],
        'video/x-m4v' => ['m4v', 128 * 1024 * 1024],
    ];

    /** What finfo names some of those types. */
    private const MEDIA_ALIASES = [
        'audio/mp3' => 'audio/mpeg',
        'audio/x-m4a' => 'audio/mp4',
        'audio/x-wav' => 'audio/wav',
        'audio/x-flac' => 'audio/flac',
        'audio/x-hx-aac-adts' => 'audio/aac',
    ];

    /** @var WeakMap<UploadedFileInterface, ImageFileEntity> */
    private WeakMap $memo;

    /** @var WeakMap<UploadedFileInterface, bool> */
    private WeakMap $public;

    public function __construct(
        private CdnInterface $cdn,
        private ImageUploadHelper $images,
    ) {
        $this->memo = new WeakMap();
        $this->public = new WeakMap();
    }

    /**
     * Every input file on a generation's params, in submission order, each
     * marked with the zone it came in (`slot`: images, frames, media_<key>) so
     * Remix puts it back where it was (27/10). Pictures wherever they came;
     * videos and sounds from a media zone too, and each numbered (`position`)
     * in the order received, whatever its zone (recette 02/11).
     *
     * A file that cannot be stored is skipped rather than fatal: losing the
     * record of a reference image is not a reason to fail a generation the
     * provider is perfectly able to run.
     *
     * @return AbstractFileEntity[]
     */
    public function storeAll(
        array $params,
        WorkspaceEntity $workspace,
        ?UserEntity $user = null,
    ): array {
        $files = [];

        foreach ($params as $key => $value) {
            $key = (string) $key;
            $isZone = in_array($key, ['images', 'frames'], true) || str_starts_with($key, 'media_');
            if (!$isZone || !is_array($value)) {
                continue;
            }

            foreach ($value as $file) {
                if (!$file instanceof UploadedFileInterface) {
                    continue;
                }

                try {
                    $stored = str_starts_with($key, 'media_') && $this->mediaType($file) !== null
                        ? $this->storeMedia($file, $workspace, $user)
                        : $this->store($file, $workspace, $user);
                    $stored->addMeta('slot', $key);
                    $stored->addMeta('position', count($files));
                    $files[] = $stored;
                } catch (Throwable) {
                    // Unsupported or unreadable upload. The provider will
                    // decide for itself whether it can use the file; all we
                    // lose here is the record of it.
                }
            }
        }

        return $files;
    }

    /**
     * @throws InvalidArgumentException on an unsupported image type
     */
    public function store(
        UploadedFileInterface $file,
        WorkspaceEntity $workspace,
        ?UserEntity $user = null,
        bool $public = false,
    ): ImageFileEntity {
        if (isset($this->memo[$file])) {
            $entity = $this->memo[$file];

            // A later caller needs the object reachable by the provider and
            // the first one did not: widen it in place rather than uploading
            // a second copy.
            if ($public && !($this->public[$file] ?? false)) {
                $this->cdn->setVisibility(
                    $entity->getObjectKey()->value,
                    Visibility::PUBLIC
                );

                $this->public[$file] = true;
            }

            return $entity;
        }

        $type = $this->images->resolveType($file);

        if (!in_array($type['mime'], self::ALLOWED_MIME, true)) {
            throw new InvalidArgumentException('Unsupported image type');
        }

        $contents = $this->read($file);

        $key = $this->cdn->generatePath($type['ext'], $workspace, $user);
        $this->cdn->write(
            $key,
            $contents,
            $public ? ['visibility' => Visibility::PUBLIC] : []
        );

        $image = imagecreatefromstring($contents);
        $width = imagesx($image);
        $height = imagesy($image);

        $entity = new ImageFileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($key),
            new Url($this->cdn->getUrl($key)),
            new Size($file->getSize() ?? strlen($contents)),
            new Width($width),
            new Height($height),
            BlurhashGenerator::generateBlurHash($image, $width, $height),
        );

        $entity->addMeta('name', $file->getClientFilename());
        $entity->addMeta('mime', $type['mime']);

        $this->memo[$file] = $entity;
        $this->public[$file] = $public;

        return $entity;
    }

    /**
     * A reference video or sound, kept private: only Remix reads it back.
     * Copied in chunks rather than read whole, a video can be large.
     *
     * @throws InvalidArgumentException on an unsupported type or size
     */
    private function storeMedia(
        UploadedFileInterface $file,
        WorkspaceEntity $workspace,
        ?UserEntity $user,
    ): FileEntity {
        $mime = $this->mediaType($file);
        if ($mime === null) {
            throw new InvalidArgumentException('Unsupported media type');
        }

        [$ext, $max] = self::MEDIA_POLICY[$mime];
        if (($file->getSize() ?? 0) > $max) {
            throw new InvalidArgumentException('Media exceeds the allowed size');
        }

        $stream = $file->getStream();
        $copy = fopen('php://temp', 'w+b');
        if ($copy === false) {
            throw new InvalidArgumentException('Media could not be read');
        }

        try {
            $this->rewind($stream);
            $size = 0;
            while (!$stream->eof()) {
                $chunk = $stream->read(1024 * 1024);
                if ($chunk === '') {
                    break;
                }

                $size += strlen($chunk);
                if ($size > $max) {
                    throw new InvalidArgumentException('Media exceeds the allowed size');
                }

                fwrite($copy, $chunk);
            }
            $this->rewind($stream);
            rewind($copy);

            $key = $this->cdn->generatePath($ext, $workspace, $user);
            $this->cdn->writeStream($key, $copy);
        } finally {
            fclose($copy);
        }

        $entity = new FileEntity(
            new Storage($this->cdn->getAdapterLookupKey()),
            new ObjectKey($key),
            new Url($this->cdn->getUrl($key)),
            new Size($size),
        );

        $entity->addMeta('name', $file->getClientFilename());
        $entity->addMeta('mime', $mime);

        return $entity;
    }

    /**
     * The video or sound type the bytes say, never the one the client
     * declared. Null for anything else, pictures included.
     */
    private function mediaType(UploadedFileInterface $file): ?string
    {
        try {
            $stream = $file->getStream();
            $this->rewind($stream);
            $head = $stream->read(64 * 1024);
            $this->rewind($stream);
        } catch (Throwable) {
            return null;
        }

        $mime = $head === '' ? false : (new finfo(FILEINFO_MIME_TYPE))->buffer($head);
        if (!is_string($mime)) {
            return null;
        }

        $mime = self::MEDIA_ALIASES[$mime] ?? $mime;

        return isset(self::MEDIA_POLICY[$mime]) ? $mime : null;
    }

    /**
     * The params as they should be remembered: what the user submitted, minus
     * the upload objects, which serialize to `{}` and are held as file
     * entities instead.
     */
    public static function sanitizeParams(array $params): array
    {
        $clean = [];

        foreach ($params as $key => $value) {
            if ($value instanceof UploadedFileInterface) {
                continue;
            }

            if (is_array($value)) {
                $value = self::sanitizeParams($value);

                if ($value === []) {
                    continue;
                }
            }

            $clean[$key] = $value;
        }

        return $clean;
    }

    /**
     * Drop objects belonging to a generation that never happened. Best effort:
     * a leftover object is a smaller problem than masking the original error.
     *
     * @param AbstractFileEntity[] $files
     */
    public function discard(array $files): void
    {
        foreach ($files as $file) {
            try {
                $this->cdn->delete($file->getObjectKey()->value);
            } catch (Throwable) {
                // Ignored on purpose.
            }
        }
    }

    /**
     * Rewind on both sides of the read. Before, because a provider may have
     * consumed the stream already; after, because several of them read it
     * without rewinding first and would otherwise get nothing.
     */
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
