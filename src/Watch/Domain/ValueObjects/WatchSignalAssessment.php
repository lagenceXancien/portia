<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

final readonly class WatchSignalAssessment
{
    public bool $primaryOfficial;

    public function __construct(
        public WatchSignalSeverity $severity,
        public float $confidence,
        public float $novelty,
        public int $corroborationCount,
        WatchSourceAuthority $authority = WatchSourceAuthority::STANDARD,
    ) {
        $this->primaryOfficial = $authority === WatchSourceAuthority::PRIMARY;
    }
}
