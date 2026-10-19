<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

final readonly class SharePointWriteResult
{
    public function __construct(
        public string $id,
        public ?string $etag,
        public string $webUrl,
        public int $size = 0,
        public ?string $modifiedAt = null,
    ) {
    }
}
