<?php

declare(strict_types=1);

namespace Ai\Domain\Entities\Traits;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

trait WebIngestionJobSynchronization
{
    #[ORM\Column(type: Types::STRING, length: 64, name: 'sync_lease_token', nullable: true)]
    private ?string $syncLeaseToken = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'sync_lease_expires_at', nullable: true)]
    private ?DateTimeInterface $syncLeaseExpiresAt = null;

    public function getSyncLeaseToken(): ?string
    {
        return $this->syncLeaseToken;
    }

    public function getSyncLeaseExpiresAt(): ?DateTimeInterface
    {
        return $this->syncLeaseExpiresAt;
    }

    public function acquireSyncLease(
        string $token,
        DateTimeImmutable $now,
        int $ttlSeconds = 120,
    ): bool {
        if (
            $this->syncLeaseToken !== null
            && $this->syncLeaseExpiresAt !== null
            && $this->syncLeaseExpiresAt > $now
        ) {
            return false;
        }

        $this->syncLeaseToken = $token;
        $this->syncLeaseExpiresAt = $now->modify(
            '+' . max(1, $ttlSeconds) . ' seconds',
        );

        return true;
    }

    public function releaseSyncLease(string $token): void
    {
        if ($this->syncLeaseToken !== $token) {
            return;
        }

        $this->syncLeaseToken = null;
        $this->syncLeaseExpiresAt = null;
    }

    public function renewSyncLease(
        string $token,
        DateTimeImmutable $now,
        int $ttlSeconds = 120,
    ): bool {
        if ($this->syncLeaseToken !== $token) {
            return false;
        }

        $this->syncLeaseExpiresAt = $now->modify(
            '+' . max(1, $ttlSeconds) . ' seconds',
        );

        return true;
    }
}
