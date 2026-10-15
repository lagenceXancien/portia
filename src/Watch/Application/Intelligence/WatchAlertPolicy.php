<?php

declare(strict_types=1);

namespace Watch\Application\Intelligence;

use Watch\Domain\ValueObjects\WatchSignalDisposition;
use Watch\Domain\ValueObjects\WatchSignalSeverity;

final class WatchAlertPolicy
{
    public function decide(
        WatchSignalSeverity $severity,
        float $confidence,
        float $novelty,
        int $independentSources,
        bool $primaryOfficial,
        float $minConfidence = 0.85,
        float $minNovelty = 0.70,
    ): WatchSignalDisposition {
        if ($severity === WatchSignalSeverity::CRITICAL) {
            if (
                $confidence >= $minConfidence
                && $novelty >= $minNovelty
                && ($independentSources >= 2 || $primaryOfficial)
            ) {
                return WatchSignalDisposition::IMMEDIATE;
            }
            return WatchSignalDisposition::REVIEW;
        }

        if ($confidence >= 0.50 && $novelty >= 0.20) {
            return WatchSignalDisposition::DIGEST;
        }

        return WatchSignalDisposition::DISMISSED;
    }
}
