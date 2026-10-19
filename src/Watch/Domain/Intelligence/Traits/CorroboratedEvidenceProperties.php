<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence\Traits;

use DateTimeImmutable;
use Watch\Domain\ValueObjects\WatchSignalType;

trait CorroboratedEvidenceProperties
{
    public readonly string $semanticKey;
    /** @var non-empty-list<string> */
    public readonly array $evidenceRefs;
    /** @var list<string> */
    public readonly array $sourceDomains;
    public readonly ?DateTimeImmutable $publishedAt;
    /** @var list<string> */
    public readonly array $sourceUrls;
    public readonly string $sourceQuote;
    public readonly WatchSignalType $type;
    public readonly ?DateTimeImmutable $eventDate;
}
