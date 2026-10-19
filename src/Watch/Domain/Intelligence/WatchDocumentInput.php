<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

use DateTimeImmutable;
use Watch\Domain\ValueObjects\WatchSourceProfile;

final readonly class WatchDocumentInput
{
    public float $sourceReliability;
    public bool $sourcePrimary;

    public function __construct(
        public string $url,
        public string $content,
        public string $contentType,
        public string $evidenceRef,
        WatchSourceProfile $source = new WatchSourceProfile(),
        public ?string $previousContent = null,
        /** When the source published the content, not when we collected it. */
        public ?DateTimeImmutable $publishedAt = null,
    ) {
        $this->sourceReliability = $source->reliability;
        $this->sourcePrimary = $source->isPrimary();
    }
}
