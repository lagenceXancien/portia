<?php

declare(strict_types=1);

namespace Microsoft\Application\Write;

use DateTimeImmutable;

final readonly class SharePointWritePreview
{
    public function __construct(
        public string $confirmationToken,
        public DateTimeImmutable $expiresAt,
        public string $action,
        public string $destination,
        public string $name,
        public int $size,
    ) {
    }
}
