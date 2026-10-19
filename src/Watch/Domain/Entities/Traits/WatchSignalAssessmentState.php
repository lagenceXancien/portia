<?php

declare(strict_types=1);

namespace Watch\Domain\Entities\Traits;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Watch\Domain\ValueObjects\WatchSignalAssessment;
use Watch\Domain\ValueObjects\WatchSignalSeverity;

trait WatchSignalAssessmentState
{
    #[ORM\Column(type: Types::TEXT)]
    private string $claim;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: WatchSignalSeverity::class)]
    private WatchSignalSeverity $severity;

    #[ORM\Column(type: Types::FLOAT)]
    private float $confidence;

    #[ORM\Column(type: Types::FLOAT)]
    private float $novelty;

    #[ORM\Column(type: Types::INTEGER, name: 'corroboration_count')]
    private int $corroborationCount;

    #[ORM\Column(type: Types::BOOLEAN, name: 'primary_official')]
    private bool $primaryOfficial;

    protected function initializeSignalAssessment(string $claim, WatchSignalAssessment $assessment): void
    {
        $claim = trim($claim);
        if ($claim === '') {
            throw new InvalidArgumentException('Every signal requires a claim and at least one evidence reference.');
        }
        if (
            $assessment->confidence < 0.0
            || $assessment->confidence > 1.0
            || $assessment->novelty < 0.0
            || $assessment->novelty > 1.0
        ) {
            throw new InvalidArgumentException('Signal scores must be between zero and one.');
        }
        $this->claim = $claim;
        $this->severity = $assessment->severity;
        $this->confidence = $assessment->confidence;
        $this->novelty = $assessment->novelty;
        $this->corroborationCount = max(0, $assessment->corroborationCount);
        $this->primaryOfficial = $assessment->primaryOfficial;
    }

    public function getClaim(): string
    {
        return $this->claim;
    }

    public function getSeverity(): WatchSignalSeverity
    {
        return $this->severity;
    }

    public function getConfidence(): float
    {
        return $this->confidence;
    }

    public function getNovelty(): float
    {
        return $this->novelty;
    }

    public function getCorroborationCount(): int
    {
        return $this->corroborationCount;
    }

    public function isPrimaryOfficial(): bool
    {
        return $this->primaryOfficial;
    }
}
