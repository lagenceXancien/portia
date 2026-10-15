<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class WatchSignalEvidence
{
    /** @var non-empty-list<string> */
    public array $references;

    /**
     * @param list<string> $references
     * @param list<string> $sourceDomains
     * @param list<string> $sourceUrls
     */
    public function __construct(
        public string $semanticKey,
        array $references,
        public array $sourceDomains = [],
        public ?DateTimeImmutable $publishedAt = null,
        public ?WatchSignalType $type = null,
        public ?DateTimeImmutable $eventDate = null,
        public array $sourceUrls = [],
        public string $sourceQuote = '',
    ) {
        if ($references === []) {
            throw new InvalidArgumentException('Signal evidence references cannot be empty.');
        }
        $this->references = $references;
    }
}
