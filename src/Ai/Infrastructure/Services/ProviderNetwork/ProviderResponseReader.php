<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

use Ai\Domain\Exceptions\ApiException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/** Bounded reader for authenticated provider API responses. */
final class ProviderResponseReader
{
    public const MAX_CONTROL_BYTES = 1024 * 1024;
    public const MAX_RESULT_JSON_BYTES = 40 * 1024 * 1024;

    public static function read(
        ResponseInterface $response,
        int $maxBytes = self::MAX_CONTROL_BYTES,
        bool $allowEmpty = false,
    ): string {
        if ($maxBytes < 1) {
            throw new ApiException('The provider response limit is invalid.');
        }

        $length = trim($response->getHeaderLine('Content-Length'));
        if ($length !== '' && (!ctype_digit($length) || (int) $length > $maxBytes)) {
            throw new ApiException('The provider response is too large.');
        }

        try {
            $stream = $response->getBody();
            $contents = '';
            while (true) {
                $remaining = $maxBytes + 1 - strlen($contents);
                if ($remaining < 1) {
                    throw new ApiException('The provider response is too large.');
                }

                $chunk = $stream->read(min(8192, $remaining));
                if ($chunk === '') {
                    if ($stream->eof()) {
                        break;
                    }

                    throw new ApiException(
                        'The provider response could not be read safely.',
                    );
                }
                $contents .= $chunk;

                if ($stream->eof()) {
                    break;
                }
            }
        } catch (ApiException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new ApiException(
                'The provider response could not be read safely.',
                previous: $error,
            );
        }

        if (strlen($contents) > $maxBytes) {
            throw new ApiException('The provider response is too large.');
        }
        if ($contents === '' && !$allowEmpty) {
            throw new ApiException('The provider response is empty.');
        }

        return $contents;
    }
}
