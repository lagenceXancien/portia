<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Exceptions\ApiException;

final class OpenAiThumbnailDecoder
{
    public function __construct(
        private OpenAiProviderTools $tools,
    ) {
    }

    public function decode(string $contents): OpenAiThumbnailMetadata
    {
        $image = imagecreatefromstring($contents);
        if (!$image) {
            throw new ApiException('OpenAI returned an invalid thumbnail.');
        }

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            $blurHash = $this->tools->blurHash($image, $width, $height);
        } finally {
            imagedestroy($image);
        }

        return new OpenAiThumbnailMetadata($width, $height, $blurHash);
    }
}
