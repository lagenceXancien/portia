<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence\Traits;

use Watch\Domain\ValueObjects\WatchSignalSeverity;

trait CorroboratedAssessmentProperties
{
    public readonly WatchSignalSeverity $severity;
    public readonly float $confidence;
    public readonly float $novelty;
    public readonly int $corroborationCount;
    public readonly bool $primaryOfficial;
}
