<?php

declare(strict_types=1);

namespace Watch\Domain\Entities\Traits;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Watch\Domain\ValueObjects\WatchHealth;
use Watch\Domain\ValueObjects\WatchStatus;

trait WatchHealthState
{
    #[ORM\Column(type: Types::STRING, length: 16, enumType: WatchHealth::class)]
    private WatchHealth $health = WatchHealth::HEALTHY;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'last_run_at', nullable: true)]
    private ?DateTimeInterface $lastRunAt = null;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'last_error_code', nullable: true)]
    private ?string $lastErrorCode = null;

    #[ORM\Column(type: Types::TEXT, name: 'last_error_message', nullable: true)]
    private ?string $lastErrorMessage = null;

    #[ORM\Column(type: Types::INTEGER, name: 'consecutive_failures')]
    private int $consecutiveFailures = 0;

    public function getHealth(): WatchHealth
    {
        return $this->health;
    }

    public function getLastRunAt(): ?DateTimeInterface
    {
        return $this->lastRunAt;
    }

    public function getLastErrorCode(): ?string
    {
        return $this->lastErrorCode;
    }

    public function getLastErrorMessage(): ?string
    {
        return $this->lastErrorMessage;
    }

    public function getConsecutiveFailures(): int
    {
        return $this->consecutiveFailures;
    }

    public function recordSuccess(?DateTimeImmutable $timestamp = null): self
    {
        $timestamp ??= new DateTimeImmutable();
        $this->health = WatchHealth::HEALTHY;
        $this->consecutiveFailures = 0;
        $this->lastErrorCode = null;
        $this->lastErrorMessage = null;
        $this->lastRunAt = $timestamp;
        $this->updatedAt = $timestamp;
        $this->nextRunAt = $this->status === WatchStatus::ACTIVE
            ? $timestamp->add(new DateInterval('PT' . $this->frequencyMinutes . 'M'))
            : null;
        return $this;
    }

    /**
     * Une exécution qui a livré malgré des sources perdues : dégradée, pas en panne.
     * Elle rompt la suite d'échecs ; trois partielles n'étaient pas « En erreur » (24/09).
     */
    public function recordPartial(?DateTimeImmutable $timestamp = null): self
    {
        $this->recordSuccess($timestamp);
        $this->health = WatchHealth::DEGRADED;
        $this->lastErrorCode = 'partial_run';
        $this->lastErrorMessage = 'The watch produced a partial result.';
        return $this;
    }

    public function recordFailure(
        string $code,
        string $safeMessage,
        ?DateTimeImmutable $timestamp = null,
    ): self {
        $timestamp ??= new DateTimeImmutable();
        ++$this->consecutiveFailures;
        $this->health = $this->consecutiveFailures >= 3 ? WatchHealth::ERROR : WatchHealth::DEGRADED;
        $this->lastErrorCode = mb_substr(trim($code), 0, 64);
        $this->lastErrorMessage = mb_substr(trim($safeMessage), 0, 1000);
        $this->lastRunAt = $timestamp;
        $this->updatedAt = $timestamp;
        $this->nextRunAt = $this->status === WatchStatus::ACTIVE
            ? $timestamp->add(new DateInterval('PT' . $this->frequencyMinutes . 'M'))
            : null;
        return $this;
    }
}
