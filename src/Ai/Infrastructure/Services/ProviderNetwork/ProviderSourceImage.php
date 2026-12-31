<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

use Ai\Domain\Exceptions\DomainException;
use finfo;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Psr\Http\Message\UploadedFileInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;

/**
 * The image « Edit » asks a direct provider to change (#701).
 *
 * ImagesApi checks `source_image_id` and writes the chosen output's object
 * key (`source_image_object_key`) when the file is in this site's storage.
 * The fal adapter read it; the OpenAI, xAI and Luma adapters did not, and ran
 * a paid text-to-image instead. They read it from here.
 *
 * A file kept in another storage only has its URL: the adapters that need
 * the bytes refuse it, before any credit is reserved, and the person can
 * attach the same image as a reference, which ImagesApi reads from any
 * storage.
 */
final class ProviderSourceImage
{
    public const NOT_IN_STORAGE = 'The image to edit cannot be read from storage; attach it as a reference instead.';

    private const MAX_BYTES = 25 * 1024 * 1024;

    /**
     * The object key of the image to edit, or null when nothing is edited.
     *
     * @param array<array-key,mixed> $params
     */
    public static function objectKey(array $params): ?string
    {
        $key = self::text($params['source_image_object_key'] ?? null);
        if ($key !== '') {
            return $key;
        }

        if (self::text($params['source_image_url'] ?? null) !== '') {
            throw new DomainException(self::NOT_IN_STORAGE);
        }

        return null;
    }

    /**
     * The image to edit as an upload, its type read from its bytes, or null.
     *
     * @param array<array-key,mixed> $params
     *
     * @SuppressWarnings(PHPMD.StaticAccess) the storage reader is stateless too
     */
    public static function upload(CdnInterface $cdn, array $params): ?UploadedFileInterface
    {
        $key = self::objectKey($params);
        if ($key === null) {
            return null;
        }

        $contents = ProviderStorageReader::read($cdn, $key, self::MAX_BYTES);
        $mime = strtolower((string) (new finfo(FILEINFO_MIME_TYPE))->buffer($contents));
        $extension = match ($mime) {
            'image/gif' => 'gif',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        };

        return new UploadedFile(
            (new StreamFactory())->createStream($contents),
            strlen($contents),
            UPLOAD_ERR_OK,
            'source-image.' . $extension,
            $mime,
        );
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
