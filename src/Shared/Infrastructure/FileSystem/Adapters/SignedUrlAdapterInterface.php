<?php

declare(strict_types=1);

namespace Shared\Infrastructure\FileSystem\Adapters;

/**
 * An adapter whose files are not publicly readable: the application serves
 * them after an access check, through a storage URL signed for a short time.
 */
interface SignedUrlAdapterInterface
{
    /**
     * URL of the storage itself, valid for $ttl seconds.
     *
     * @param string $path Path (object key) of the file
     * @param int $ttl Validity in seconds
     * @param string $disposition "inline" to display the file, "attachment"
     * to make the browser save it
     */
    public function storageUrl(string $path, int $ttl, string $disposition): string;
}
