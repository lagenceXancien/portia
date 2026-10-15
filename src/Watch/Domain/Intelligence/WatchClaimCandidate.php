<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

use DateTimeImmutable;
use InvalidArgumentException;
use Watch\Domain\ValueObjects\WatchSignalSeverity;
use Watch\Domain\ValueObjects\WatchSignalType;
use Watch\Domain\ValueObjects\WatchSourceAuthority;

final readonly class WatchClaimCandidate
{
    public string $semanticKey;

    /**
     * Explanatory material is not new, whatever score it arrived with. The
     * invariant lives here rather than in whoever parsed the model's answer:
     * no extractor, and no later re-wrapping, can produce a background claim
     * that still looks like news.
     */
    public float $novelty;
    public bool $primaryOfficial;

    /**
     * @param WatchSignalType $type nature of the reported change; explanatory
     *        material carries BACKGROUND and is scored as not new at all
     * @param null|DateTimeImmutable $eventDate date the document itself gives
     *        for the change, never inferred
     */
    public function __construct(
        public string $claim,
        public WatchSignalSeverity $severity,
        public float $confidence,
        float $novelty,
        public string $sourceQuote,
        WatchSourceAuthority $authority = WatchSourceAuthority::STANDARD,
        public WatchSignalType $type = WatchSignalType::ANNOUNCEMENT,
        public ?DateTimeImmutable $eventDate = null,
    ) {
        $claim = trim($this->claim);
        $quote = trim($this->sourceQuote);
        if ($claim === '' || $quote === '') {
            throw new InvalidArgumentException('A watch claim requires a claim and a source quote.');
        }
        if ($this->confidence < 0.0 || $this->confidence > 1.0 || $novelty < 0.0 || $novelty > 1.0) {
            throw new InvalidArgumentException('Watch claim scores must be between zero and one.');
        }
        $this->primaryOfficial = $authority === WatchSourceAuthority::PRIMARY;
        $this->novelty = $this->type === WatchSignalType::BACKGROUND ? 0.0 : $novelty;
        $this->semanticKey = hash('sha256', self::canonicalClaim($claim));
    }

    private static function canonicalClaim(string $claim): string
    {
        $claim = mb_strtolower(trim($claim));
        $claim = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $claim) ?? $claim;
        return trim(preg_replace('/\s+/u', ' ', $claim) ?? $claim);
    }
}
