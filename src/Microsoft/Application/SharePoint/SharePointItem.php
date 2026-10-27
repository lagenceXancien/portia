<?php

declare(strict_types=1);

namespace Microsoft\Application\SharePoint;

use DateTimeImmutable;

final readonly class SharePointItem
{
    public function __construct(
        public string $id,
        public string $displayName,
        public bool $folder,
        public int $size,
        public ?string $etag,
        public ?string $ctag,
        public ?DateTimeImmutable $modifiedAt,
        public string $webUrl,
        public ?string $parentId,
        public ?string $mimeType = null,
        public ?string $modifiedBy = null,
    ) {
    }
}
