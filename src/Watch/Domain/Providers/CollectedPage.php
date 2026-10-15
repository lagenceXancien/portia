<?php

declare(strict_types=1);

namespace Watch\Domain\Providers;

final readonly class CollectedPage
{
    /** @param array<string,mixed> $metadata */
    public function __construct(
        public string $url,
        public string $content,
        public string $contentType,
        public ?string $title = null,
        public ?string $publishedAt = null,
        public array $metadata = [],
    ) {
    }
}
