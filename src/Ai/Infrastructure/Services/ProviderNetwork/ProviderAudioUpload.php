<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

use Ai\Domain\Exceptions\ApiException;
use Psr\Http\Message\UploadedFileInterface;

final readonly class ProviderAudioUpload
{
    private const MAX_BYTES = 25 * 1024 * 1024;

    private function __construct(
        public string $contents,
        public string $contentType,
        public string $extension,
        public string $filename,
    ) {
    }

    public static function fromUploadedFile(UploadedFileInterface $file): self
    {
        return self::fromBytes(
            ProviderUploadReader::read($file, self::MAX_BYTES),
            (string) $file->getClientMediaType(),
            (string) $file->getClientFilename(),
        );
    }

    public static function fromBytes(
        string $contents,
        string $contentType,
        string $filename,
    ): self {
        if ($contents === '' || strlen($contents) > self::MAX_BYTES) {
            throw new ApiException('The provider audio upload is empty or too large.');
        }

        $media = ProviderMediaInspector::inspectAudio($contents, $contentType);
        $filename = trim($filename);
        if (preg_match('/[\x00-\x1F\x7F]/', $filename)) {
            throw new ApiException('The provider audio filename is invalid.');
        }

        $extension = strtolower(pathinfo(
            str_replace('\\', '/', $filename),
            PATHINFO_EXTENSION,
        ));
        $accepted = match ($media->extension) {
            'm4a' => ['m4a', 'mp4'],
            'ogg' => ['oga', 'ogg'],
            default => [$media->extension],
        };
        if ($extension !== '' && !in_array($extension, $accepted, true)) {
            throw new ApiException('The provider audio filename extension is not allowed.');
        }

        return new self(
            $contents,
            $media->contentType,
            $media->extension,
            'provider-audio.' . $media->extension,
        );
    }
}
