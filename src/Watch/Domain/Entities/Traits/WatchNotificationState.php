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

    /** « Report every change of the page » (trou n°14): the passages that changed, without the AI's sorting. */
    #[ORM\Column(type: Types::BOOLEAN, name: 'every_change', options: ['default' => false])]
    private bool $everyChange = false;

    /**
     * Who else is told (trou n°9): « user:<id> » and « team:<folder id> » entries, and the people who asked to stop.
     *
     * @var array{recipients?:list<string>,muted?:list<string>}|null
     */
    #[ORM\Column(type: Types::JSON, name: 'alert_recipients', nullable: true)]
    private ?array $alertRecipients = null;

    /** @return list<string> */
    public function getAlertRecipients(): array
    {
        return $this->alertRecipients['recipients'] ?? [];
    }

    /** @return list<string> the ids of the people who asked to stop */
    public function getMutedRecipients(): array
    {
        return $this->alertRecipients['muted'] ?? [];
    }

    /** @param list<string> $recipients */
    public function setAlertRecipients(array $recipients): self
    {
        $this->alertRecipients = ['recipients' => array_values($recipients), 'muted' => $this->getMutedRecipients()];
        $this->touch();
        return $this;
    }

    public function muteRecipient(string $userId): self
    {
        $muted = array_values(array_unique([...$this->getMutedRecipients(), $userId]));
        $this->alertRecipients = ['recipients' => $this->getAlertRecipients(), 'muted' => $muted];
        $this->touch();
        return $this;
    }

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

    public function reportsEveryChange(): bool
    {
        return $this->everyChange;
    }

    public function reportEveryChange(bool $everyChange): self
    {
        $this->everyChange = $everyChange;
        $this->touch();
        return $this;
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
