<?php

declare(strict_types=1);

namespace Ai\Infrastructure\Services\ProviderNetwork;

use Ai\Domain\Exceptions\ApiException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Throwable;

/** Reads an authorized stored source without buffering beyond its hard limit. */
final class ProviderStorageReader
{
    public static function read(
        CdnInterface $storage,
        string $objectKey,
        int $maxBytes,
    ): string {
        if (trim($objectKey) === '' || $maxBytes < 1) {
            throw new ApiException('The stored provider source is invalid.');
        }

        $stream = null;
        try {
            $stream = $storage->readStream($objectKey);
            if (!is_resource($stream)) {
                throw new ApiException(
                    'The stored provider source could not be read safely.',
                );
            }

            $contents = '';
            while (!feof($stream)) {
                $remaining = $maxBytes + 1 - strlen($contents);
                if ($remaining < 1) {
                    throw new ApiException(
                        'The stored provider source is too large.',
                    );
                }

                $chunk = fread($stream, min(8192, $remaining));
                if ($chunk === false) {
                    throw new ApiException(
                        'The stored provider source could not be read safely.',
                    );
                }
                if ($chunk === '') {
                    if (feof($stream)) {
                        break;
                    }
                    throw new ApiException(
                        'The stored provider source could not be read safely.',
                    );
                }
                $contents .= $chunk;
            }
        } catch (ApiException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new ApiException(
                'The stored provider source could not be read safely.',
                previous: $error,
            );
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($contents === '' || strlen($contents) > $maxBytes) {
            throw new ApiException(
                'The stored provider source is empty or too large.',
            );
        }

        return $contents;
    }
}
