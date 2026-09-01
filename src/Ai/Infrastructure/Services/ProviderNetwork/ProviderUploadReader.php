<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

use Ai\Domain\Exceptions\ApiException;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;

final class ProviderUploadReader
{
    public static function read(
        UploadedFileInterface $file,
        int $maxBytes,
    ): string {
        if ($maxBytes < 1 || $file->getError() !== UPLOAD_ERR_OK) {
            throw new ApiException('The provider upload is incomplete.');
        }

        $declaredSize = $file->getSize();
        if ($declaredSize !== null && $declaredSize > $maxBytes) {
            throw new ApiException('The provider upload is too large.');
        }

        try {
            $stream = $file->getStream();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }

            $contents = '';
            while (true) {
                $remaining = $maxBytes + 1 - strlen($contents);
                if ($remaining < 1) {
                    throw new ApiException('The provider upload is too large.');
                }

                $chunk = $stream->read(min(8192, $remaining));
                if ($chunk === '') {
                    if ($stream->eof()) {
                        break;
                    }

                    throw new ApiException('The provider upload could not be read safely.');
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
                'The provider upload could not be read safely.',
                previous: $error,
            );
        }

        if ($contents === '' || strlen($contents) > $maxBytes) {
            throw new ApiException('The provider upload is empty or too large.');
        }

        return $contents;
    }
}
