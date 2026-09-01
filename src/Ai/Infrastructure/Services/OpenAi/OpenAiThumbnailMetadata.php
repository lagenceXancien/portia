<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use File\Domain\ValueObjects\BlurHash;

final readonly class OpenAiThumbnailMetadata
{
    public function __construct(
        public int $width,
        public int $height,
        public BlurHash $blurHash,
    ) {
    }
}
