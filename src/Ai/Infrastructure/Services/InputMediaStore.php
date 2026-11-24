<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services;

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
     * Remix puts it back where it was (27/10). Only pictures are kept.
     *
     * A file that cannot be stored is skipped rather than fatal: losing the
     * record of a reference image is not a reason to fail a generation the
     * provider is perfectly able to run.
     *
     * @return ImageFileEntity[]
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
                    $stored = $this->store($file, $workspace, $user);
                    $stored->addMeta('slot', $key);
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
     * @param ImageFileEntity[] $files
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
