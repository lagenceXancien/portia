<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

use DateTimeImmutable;
use InvalidArgumentException;
use Watch\Domain\ValueObjects\WatchSourceProfile;

final readonly class EvidenceBackedClaim
{
    public string $domain;

    public function __construct(
        public WatchClaimCandidate $candidate,
        public string $evidenceRef,
        public string $sourceUrl,
        WatchSourceProfile $source = new WatchSourceProfile(),
        public ?DateTimeImmutable $publishedAt = null,
    ) {
        if (trim($this->evidenceRef) === '' || filter_var($this->sourceUrl, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Evidence-backed claims require an evidence reference and source URL.');
        }
        $this->domain = mb_strtolower((string) parse_url($this->sourceUrl, PHP_URL_HOST));
        $this->sourceReliability = $source->reliability;
        $this->sourcePrimary = $source->isPrimary();
    }

    public float $sourceReliability;
    public bool $sourcePrimary;
}
