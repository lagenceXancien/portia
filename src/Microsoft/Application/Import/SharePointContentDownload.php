<?php

declare(strict_types=1);

namespace Microsoft\Application\Import;

final readonly class SharePointContentDownload
{
    public function __construct(
        public string $privatePath,
        public int $bytes,
        public string $sha256,
        public string $mimeType,
    ) {
    }
}
