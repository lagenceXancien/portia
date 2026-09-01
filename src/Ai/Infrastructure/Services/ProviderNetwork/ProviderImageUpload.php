<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

use Ai\Domain\Exceptions\ApiException;
use ErrorException;
use GdImage;
use Psr\Http\Message\UploadedFileInterface;

/** A decoded, bounded bitmap safe to expose to an AI provider. */
final readonly class ProviderImageUpload
{
    private const MAX_BYTES = 25 * 1024 * 1024;
    private const MAX_DIMENSION = 16384;
    private const MAX_PIXELS = 40_000_000;

    public string $contents;
    public string $contentType;
    public string $extension;
    public string $filename;

    public function __construct(UploadedFileInterface $file)
    {
        $contents = (new ProviderUploadReader())->read(
            $file,
            self::MAX_BYTES,
        );

        $info = $this->imageInfo($contents);
        $this->assertDimensions((int) $info[0], (int) $info[1]);
        [$contentType, $extension, $acceptedExtensions] =
            $this->serverIdentity((int) $info[2]);
        $this->assertClientIdentity(
            $file,
            $contentType,
            $acceptedExtensions,
        );
        $this->assertStrictEnvelope($contents, (int) $info[2]);
        $this->assertDecodable($contents);

        $this->contents = $contents;
        $this->contentType = $contentType;
        $this->extension = $extension;
        $this->filename = 'provider-image.' . $extension;
    }

    public static function fromUploadedFile(
        UploadedFileInterface $file,
    ): self {
        return new self($file);
    }

    /** @return array<int,mixed> */
    private function imageInfo(string $contents): array
    {
        $info = $this->withoutGdWarnings(
            static fn(): array|false => getimagesizefromstring($contents),
        );
        if (!is_array($info)) {
            throw new ApiException('The provider upload is not a supported image.');
        }

        return $info;
    }

    private function assertDimensions(int $width, int $height): void
    {
        $invalidWidth = $width < 1 || $width > self::MAX_DIMENSION;
        $invalidHeight = $height < 1 || $height > self::MAX_DIMENSION;
        if ($invalidWidth || $invalidHeight || $width * $height > self::MAX_PIXELS) {
            throw new ApiException('The provider image dimensions are not allowed.');
        }
    }

    /** @return array{string,string,list<string>} */
    private function serverIdentity(int $imageType): array
    {
        return match ($imageType) {
            IMAGETYPE_GIF => ['image/gif', 'gif', ['gif']],
            IMAGETYPE_JPEG => ['image/jpeg', 'jpg', ['jpg', 'jpeg']],
            IMAGETYPE_PNG => ['image/png', 'png', ['png']],
            IMAGETYPE_WEBP => ['image/webp', 'webp', ['webp']],
            default => throw new ApiException(
                'Only GIF, JPEG, PNG and WebP provider images are allowed.'
            ),
        };
    }

    /** @param list<string> $acceptedExtensions */
    private function assertClientIdentity(
        UploadedFileInterface $file,
        string $contentType,
        array $acceptedExtensions,
    ): void {
        if ($this->normalizeContentType($file->getClientMediaType()) !== $contentType) {
            throw new ApiException('The provider image MIME type does not match its bytes.');
        }

        $clientFilename = trim((string) $file->getClientFilename());
        if (preg_match('/[\x00-\x1F\x7F]/', $clientFilename)) {
            throw new ApiException('The provider image filename is invalid.');
        }

        $clientExtension = strtolower(pathinfo(
            str_replace('\\', '/', $clientFilename),
            PATHINFO_EXTENSION,
        ));
        if (!in_array($clientExtension, ['', ...$acceptedExtensions], true)) {
            throw new ApiException('The provider image filename extension is not allowed.');
        }
    }

    private function normalizeContentType(?string $contentType): string
    {
        $contentType = strtolower(trim(strtok((string) $contentType, ';') ?: ''));

        return match ($contentType) {
            'image/jpg' => 'image/jpeg',
            'image/x-png' => 'image/png',
            default => $contentType,
        };
    }

    private function assertStrictEnvelope(string $contents, int $type): void
    {
        if (!$this->hasStrictEnvelope($contents, $type)) {
            throw new ApiException('The provider image contains trailing or malformed data.');
        }
    }

    private function hasStrictEnvelope(string $contents, int $type): bool
    {
        return match ($type) {
            IMAGETYPE_GIF => (
                str_starts_with($contents, 'GIF87a')
                || str_starts_with($contents, 'GIF89a')
            ) && str_ends_with($contents, "\x3B"),
            IMAGETYPE_JPEG => str_starts_with($contents, "\xFF\xD8")
                && str_ends_with($contents, "\xFF\xD9"),
            IMAGETYPE_PNG => $this->hasStrictPngEnvelope($contents),
            IMAGETYPE_WEBP => $this->hasStrictWebpEnvelope($contents),
            default => false,
        };
    }

    private function hasStrictPngEnvelope(string $contents): bool
    {
        if (!str_starts_with($contents, "\x89PNG\r\n\x1A\n")) {
            return false;
        }

        $total = strlen($contents);
        $offset = 8;
        while ($offset + 12 <= $total) {
            $unpacked = unpack('Nlength', substr($contents, $offset, 4));
            $length = is_array($unpacked) ? (int) ($unpacked['length'] ?? -1) : -1;
            if ($length < 0 || $length > self::MAX_BYTES) {
                return false;
            }

            $type = substr($contents, $offset + 4, 4);
            $next = $offset + 12 + $length;
            if ($next > $total) {
                return false;
            }

            if ($type === 'IEND') {
                return $length === 0 && $next === $total;
            }

            $offset = $next;
        }

        return false;
    }

    private function hasStrictWebpEnvelope(string $contents): bool
    {
        if (
            strlen($contents) < 12
            || substr($contents, 0, 4) !== 'RIFF'
            || substr($contents, 8, 4) !== 'WEBP'
        ) {
            return false;
        }

        $unpacked = unpack('Vlength', substr($contents, 4, 4));
        $length = is_array($unpacked) ? (int) ($unpacked['length'] ?? -1) : -1;

        return $length >= 4 && $length + 8 === strlen($contents);
    }

    private function assertDecodable(string $contents): void
    {
        $image = $this->withoutGdWarnings(
            static fn(): GdImage|false => imagecreatefromstring($contents),
        );
        if (!$image instanceof GdImage) {
            throw new ApiException('The provider image could not be decoded safely.');
        }
        imagedestroy($image);
    }

    private function withoutGdWarnings(callable $operation): mixed
    {
        set_error_handler(
            static function (
                int $severity,
                string $message,
            ): never {
                throw new ErrorException($message, 0, $severity);
            },
        );
        try {
            return $operation();
        } catch (ErrorException) {
            return false;
        } finally {
            restore_error_handler();
        }
    }
}
