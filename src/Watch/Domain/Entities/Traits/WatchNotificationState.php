<?php

declare(strict_types=1);

namespace Watch\Domain\Entities\Traits;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;

trait WatchNotificationState
{
    #[ORM\Column(type: Types::FLOAT, name: 'min_confidence')]
    private float $minConfidence = 0.85;

    #[ORM\Column(type: Types::FLOAT, name: 'min_novelty')]
    private float $minNovelty = 0.70;

    #[ORM\Column(type: Types::BOOLEAN, name: 'notify_urgent')]
    private bool $notifyUrgent = true;

    #[ORM\Column(type: Types::BOOLEAN, name: 'digest_enabled')]
    private bool $digestEnabled = true;

    #[ORM\Column(type: Types::STRING, length: 5, name: 'digest_time')]
    private string $digestTime = '08:00';

    public function getMinConfidence(): float
    {
        return $this->minConfidence;
    }

    public function getMinNovelty(): float
    {
        return $this->minNovelty;
    }

    public function shouldNotifyUrgent(): bool
    {
        return $this->notifyUrgent;
    }

    public function isDigestEnabled(): bool
    {
        return $this->digestEnabled;
    }

    public function getDigestTime(): string
    {
        return $this->digestTime;
    }

    public function configureThresholds(float $confidence, float $novelty): self
    {
        if ($confidence < 0.85 || $confidence > 1.0 || $novelty < 0.70 || $novelty > 1.0) {
            throw new InvalidArgumentException(
                'Les seuils choisis affaibliraient la politique de sécurité des alertes critiques.'
            );
        }
        $this->minConfidence = $confidence;
        $this->minNovelty = $novelty;
        $this->touch();
        return $this;
    }
}
