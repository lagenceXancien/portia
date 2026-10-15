<?php

declare(strict_types=1);

namespace Watch\Infrastructure\Temporal\Execute;

use Watch\Domain\Intelligence\CorroboratedWatchSignal;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalDisposition;
use Watch\Domain\ValueObjects\WatchSignalEvidence;

final readonly class WatchSignalHydration
{
    public function __construct(
        public string $claim,
        public WatchSignalAssessment $assessment,
        public WatchSignalEvidence $evidence,
        public WatchSignalDisposition $disposition,
    ) {
    }

    public function retained(): ?CorroboratedWatchSignal
    {
        if (
            $this->disposition !== WatchSignalDisposition::DIGEST
            && $this->disposition !== WatchSignalDisposition::IMMEDIATE
        ) {
            return null;
        }

        return $this->corroborated();
    }

    /** The signal whatever its disposition: what the run looked at. */
    public function corroborated(): CorroboratedWatchSignal
    {
        return new CorroboratedWatchSignal(
            $this->claim,
            $this->assessment,
            $this->evidence,
            $this->disposition,
        );
    }
}
