<?php

declare(strict_types=1);

namespace Watch\Application\Services;

use DateTimeImmutable;
use Watch\Domain\Entities\WatchSignalEntity;
use Watch\Domain\Intelligence\CorroboratedWatchSignal;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalEvidence;
use Watch\Domain\ValueObjects\WatchSourceAuthority;

final class WatchSignalCorroborationMapper
{
    public function map(WatchSignalEntity $signal): CorroboratedWatchSignal
    {
        return new CorroboratedWatchSignal(
            $signal->getClaim(),
            new WatchSignalAssessment(
                $signal->getSeverity(),
                $signal->getConfidence(),
                $signal->getNovelty(),
                $signal->getCorroborationCount(),
                $signal->isPrimaryOfficial()
                    ? WatchSourceAuthority::PRIMARY
                    : WatchSourceAuthority::STANDARD,
            ),
            new WatchSignalEvidence(
                $signal->getSemanticKey(),
                $signal->getEvidenceRefs(),
                $signal->getSourceDomains(),
                $signal->getPublishedAt() instanceof DateTimeImmutable
                    ? $signal->getPublishedAt()
                    : null,
                $signal->getType(),
                $signal->getEventDate() instanceof DateTimeImmutable
                    ? $signal->getEventDate()
                    : null,
                $signal->getSourceUrls(),
            ),
            $signal->getDisposition(),
        );
    }
}
