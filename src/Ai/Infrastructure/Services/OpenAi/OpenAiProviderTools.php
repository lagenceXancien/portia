<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\OpenAi;

use Ai\Domain\Exceptions\ApiException;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaInspector;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaType;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderResponseReader;
use File\Domain\ValueObjects\BlurHash;
use File\Infrastructure\BlurhashGenerator;
use GdImage;
use Psr\Http\Message\ResponseInterface;

/** Instance boundary around legacy provider utilities that expose static APIs. */
final class OpenAiProviderTools
{
    public function read(
        ResponseInterface $response,
        int $maxBytes = ProviderResponseReader::MAX_CONTROL_BYTES,
    ): string {
        $contents = call_user_func(
            [ProviderResponseReader::class, 'read'],
            $response,
            $maxBytes,
        );
        if (!is_string($contents)) {
            throw new ApiException('OpenAI returned an invalid response.');
        }

        return $contents;
    }

    public function inspectVideo(
        string $contents,
        string $declaredType,
    ): ProviderMediaType {
        $media = call_user_func(
            [ProviderMediaInspector::class, 'inspectVideo'],
            $contents,
            $declaredType,
        );
        if (!$media instanceof ProviderMediaType) {
            throw new ApiException('OpenAI returned invalid video media.');
        }

        return $media;
    }

    public function inspectImage(
        string $contents,
        string $declaredType,
    ): ProviderMediaType {
        $media = call_user_func(
            [ProviderMediaInspector::class, 'inspectImage'],
            $contents,
            $declaredType,
        );
        if (!$media instanceof ProviderMediaType) {
            throw new ApiException('OpenAI returned invalid image media.');
        }

        return $media;
    }

    public function blurHash(
        GdImage $image,
        int $width,
        int $height,
    ): BlurHash {
        $blurHash = call_user_func(
            [BlurhashGenerator::class, 'generateBlurHash'],
            $image,
            $width,
            $height,
        );
        if (!$blurHash instanceof BlurHash) {
            throw new ApiException('OpenAI thumbnail metadata is invalid.');
        }

        return $blurHash;
    }
}
