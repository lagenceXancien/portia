<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

use DateTimeImmutable;

final readonly class WatchDocumentDetails
{
    /** @param array<string,mixed> $metadata */
    public function __construct(
        public ?string $title = null,
        public ?string $excerpt = null,
        public ?DateTimeImmutable $publishedAt = null,
        public array $metadata = [],
    ) {
    }
}
