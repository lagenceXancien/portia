<?php

declare(strict_types=1);

namespace Watch\Domain\Intelligence;

use Watch\Domain\Intelligence\Traits\CorroboratedAssessmentProperties;
use Watch\Domain\Intelligence\Traits\CorroboratedEvidenceProperties;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalDisposition;
use Watch\Domain\ValueObjects\WatchSignalEvidence;
use Watch\Domain\ValueObjects\WatchSignalType;

final readonly class CorroboratedWatchSignal
{
    use CorroboratedAssessmentProperties;
    use CorroboratedEvidenceProperties;

    public function __construct(
        public string $claim,
        private WatchSignalAssessment $assessment,
        private WatchSignalEvidence $evidence,
        public WatchSignalDisposition $disposition,
        WatchSignalType $fallbackType = WatchSignalType::ANNOUNCEMENT,
    ) {
        $this->severity = $assessment->severity;
        $this->confidence = $assessment->confidence;
        $this->novelty = $assessment->novelty;
        $this->corroborationCount = $assessment->corroborationCount;
        $this->primaryOfficial = $assessment->primaryOfficial;
        $this->semanticKey = $evidence->semanticKey;
        $this->evidenceRefs = $evidence->references;
        $this->sourceDomains = $evidence->sourceDomains;
        $this->publishedAt = $evidence->publishedAt;
        $this->sourceUrls = $evidence->sourceUrls;
        $this->sourceQuote = $evidence->sourceQuote;
        $this->type = $evidence->type ?? $fallbackType;
        $this->eventDate = $evidence->eventDate;
    }

    public function assessment(): WatchSignalAssessment
    {
        return $this->assessment;
    }

    public function evidence(): WatchSignalEvidence
    {
        return $this->evidence;
    }
}
