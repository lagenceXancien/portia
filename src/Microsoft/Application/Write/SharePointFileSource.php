<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use DomainException;

/**
 * Bytes to file into SharePoint, wherever they come from: a Studio's
 * output file, a page turned into Word. The stream is seekable; its hash
 * and size are taken once, here.
 */
final class SharePointFileSource
{
    public readonly int $size;

    public readonly string $hash;

    /** @param resource $stream */
    public function __construct(
        public readonly string $name,
        public readonly string $mime,
        public readonly mixed $stream,
    ) {
        if (!is_resource($stream)) {
            throw new DomainException('SharePoint upload source is unavailable.');
        }
        $context = hash_init('sha256');
        $this->size = hash_update_stream($context, $stream);
        $this->hash = hash_final($context);
        rewind($stream);
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }
}
