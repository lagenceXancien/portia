<?php

declare(strict_types=1);

namespace Watch\Domain\ValueObjects;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;

#[ORM\Embeddable]
final class WatchRunQuota
{
    public const UNRESERVED = 'unreserved';
    public const RESERVED = 'reserved';
    public const SETTLED = 'settled';
    public const RELEASED = 'released';

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'quota_period_start')]
    private DateTimeInterface $periodStart;

    #[ORM\Column(
        type: Types::DECIMAL,
        precision: 23,
        scale: 11,
        name: 'provider_credits_reserved',
    )]
    private string $reservedCredits = '0';

    #[ORM\Column(
        type: Types::DECIMAL,
        precision: 23,
        scale: 11,
        name: 'provider_credits_committed',
    )]
    private string $committedCredits = '0';

    #[ORM\Column(type: Types::STRING, length: 16, name: 'quota_status')]
    private string $status = self::UNRESERVED;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'quota_expires_at', nullable: true)]
    private ?DateTimeInterface $expiresAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'quota_settled_at', nullable: true)]
    private ?DateTimeInterface $settledAt = null;

    public function __construct(?DateTimeInterface $createdAt = null)
    {
        $this->periodStart = self::monthStart($createdAt ?? new DateTimeImmutable());
    }

    public function reserve(
        float $credits,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $expiresAt,
    ): void {
        if ($credits < 0 || !is_finite($credits)) {
            throw new InvalidArgumentException('Reserved provider credits must be finite and non-negative.');
        }
        if ($expiresAt <= $periodStart) {
            throw new InvalidArgumentException('Quota reservation expiry must follow the quota period start.');
        }
        $this->periodStart = self::monthStart($periodStart);
        $this->reservedCredits = self::creditString($credits);
        $this->committedCredits = '0';
        $this->status = self::RESERVED;
        $this->expiresAt = $expiresAt;
        $this->settledAt = null;
    }

    public function release(?DateTimeImmutable $timestamp = null): void
    {
        if ($this->status !== self::RESERVED) {
            return;
        }
        $this->reservedCredits = '0';
        $this->status = self::RELEASED;
        $this->expiresAt = null;
        $this->settledAt = $timestamp ?? new DateTimeImmutable();
    }

    public function setExpiresAt(DateTimeImmutable $expiresAt): void
    {
        if ($this->status !== self::RESERVED || $this->expiresAt === null) {
            throw new InvalidArgumentException('Only an active quota reservation can be extended.');
        }
        if ($expiresAt > $this->expiresAt) {
            $this->expiresAt = $expiresAt;
        }
    }

    public function settle(float $actualCredits, ?DateTimeImmutable $timestamp = null): void
    {
        if ($actualCredits < 0 || !is_finite($actualCredits)) {
            throw new InvalidArgumentException('Committed provider credits must be finite and non-negative.');
        }
        if (
            ($this->status === self::SETTLED && $actualCredits <= $this->committedCredits())
            || ($this->status === self::RELEASED && $actualCredits === 0.0)
        ) {
            return;
        }
        $this->reservedCredits = '0';
        $this->committedCredits = self::creditString(max($this->committedCredits(), $actualCredits));
        $this->status = $actualCredits > 0 ? self::SETTLED : self::RELEASED;
        if ($this->committedCredits() > 0) {
            $this->status = self::SETTLED;
        }
        $this->expiresAt = null;
        $this->settledAt = $timestamp ?? new DateTimeImmutable();
    }

    public function beginProviderAttempt(float $maximumCredits): void
    {
        if ($maximumCredits < 0 || !is_finite($maximumCredits)) {
            throw new InvalidArgumentException('Provider attempt credits must be finite and non-negative.');
        }
        if ($maximumCredits === 0.0) {
            return;
        }
        if ($this->status !== self::RESERVED) {
            throw new InvalidArgumentException('Provider attempt requires an active credit reservation.');
        }
        $remaining = $this->reservedCredits();
        if ($maximumCredits > $remaining + 0.000000001) {
            throw new InvalidArgumentException('Provider attempt exceeds the remaining credit reservation.');
        }
        $this->reservedCredits = self::creditString($remaining - $maximumCredits);
        $this->committedCredits = self::creditString($this->committedCredits() + $maximumCredits);
    }

    public function settleProviderAttempt(float $maximumCredits, float $actualCredits): void
    {
        if (
            $maximumCredits < 0
            || $actualCredits < 0
            || !is_finite($maximumCredits)
            || !is_finite($actualCredits)
        ) {
            throw new InvalidArgumentException('Provider attempt settlement must be finite and non-negative.');
        }
        if ($this->status !== self::RESERVED) {
            return;
        }
        $settled = max(0.0, $this->committedCredits() - $maximumCredits) + $actualCredits;
        $this->committedCredits = self::creditString($settled);
    }

    public function commitRemaining(?DateTimeImmutable $timestamp = null): void
    {
        if ($this->status !== self::RESERVED) {
            return;
        }
        $this->committedCredits = self::creditString(
            $this->committedCredits() + $this->reservedCredits(),
        );
        $this->reservedCredits = '0';
        $this->status = self::SETTLED;
        $this->expiresAt = null;
        $this->settledAt = $timestamp ?? new DateTimeImmutable();
    }

    public function periodStart(): DateTimeInterface
    {
        return $this->periodStart;
    }

    public function reservedCredits(): float
    {
        return (float) $this->reservedCredits;
    }

    public function committedCredits(): float
    {
        return (float) $this->committedCredits;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function expiresAt(): ?DateTimeInterface
    {
        return $this->expiresAt;
    }

    public function settledAt(): ?DateTimeInterface
    {
        return $this->settledAt;
    }

    private static function monthStart(DateTimeInterface $timestamp): DateTimeImmutable
    {
        return (new DateTimeImmutable($timestamp->format(DATE_ATOM)))
            ->setTimezone(new DateTimeZone('UTC'))
            ->modify('first day of this month midnight');
    }

    private static function creditString(float $credits): string
    {
        return rtrim(rtrim(number_format($credits, 11, '.', ''), '0'), '.') ?: '0';
    }
}
