<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Uploads;

final readonly class ValidatedUpload
{
    public function __construct(
        public string $contents,
        public string $filename,
        public string $extension,
        public string $mimeType,
        public int $size,
        public ?int $width = null,
        public ?int $height = null,
    ) {
    }
}
