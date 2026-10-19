<?php

declare(strict_types=1);

namespace Watch\Domain\Entities;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Watch\Domain\Entities\Traits\WatchSignalAssessmentState;
use Watch\Domain\Entities\Traits\WatchSignalEditorialState;
use Watch\Domain\Entities\Traits\WatchSignalEvidenceState;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalDisposition;
use Watch\Domain\ValueObjects\WatchSignalEvidence;

#[ORM\Entity]
#[ORM\Table(name: 'watch_signal')]
#[ORM\UniqueConstraint(name: 'UNIQ_WATCH_SIGNAL_RUN_SEMANTIC', columns: ['run_id', 'semantic_key'])]
#[ORM\Index(columns: ['watch_id', 'created_at'], name: 'IDX_WATCH_SIGNAL_HISTORY')]
#[ORM\Index(columns: ['watch_id', 'disposition', 'created_at'], name: 'IDX_WATCH_SIGNAL_REVIEW')]
#[ORM\Index(columns: ['severity', 'confidence', 'novelty'], name: 'IDX_WATCH_SIGNAL_SCORING')]
class WatchSignalEntity
{
    use WatchSignalAssessmentState;
    use WatchSignalEvidenceState;
    use WatchSignalEditorialState;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\ManyToOne(targetEntity: WatchEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchEntity $watch;

    #[ORM\ManyToOne(targetEntity: WatchRunEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchRunEntity $run;

    public function __construct(
        WatchEntity $watch,
        WatchRunEntity $run,
        string $claim,
        WatchSignalAssessment $assessment,
        WatchSignalEvidence $evidence,
        WatchSignalDisposition $disposition = WatchSignalDisposition::DIGEST,
    ) {
        if (!$run->getWatch()->getId()->equals($watch->getId())) {
            throw new InvalidArgumentException('Signal run belongs to another watch.');
        }
        $this->identifier = new Id();
        $this->watch = $watch;
        $this->run = $run;
        $this->initializeSignalAssessment($claim, $assessment);
        $this->initializeSignalEvidence($evidence);
        $this->initializeSignalEditorialState($disposition, new DateTimeImmutable());
    }

    public function getId(): Id
    {
        return $this->identifier;
    }

    public function getWatch(): WatchEntity
    {
        return $this->watch;
    }

    public function getRun(): WatchRunEntity
    {
        return $this->run;
    }
}
