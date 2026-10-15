<?php

declare(strict_types=1);

namespace Watch\Domain\Entities\Traits;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

trait WatchTimestampState
{
    #[ORM\Column(type: Types::INTEGER, name: 'lock_version')]
    #[ORM\Version]
    private int $lockVersion = 1;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'updated_at')]
    private DateTimeInterface $updatedAt;

    protected function initializeTimestamps(DateTimeImmutable $timestamp): void
    {
        $this->createdAt = $timestamp;
        $this->updatedAt = $timestamp;
    }

    protected function touch(): void
    {
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function getLockVersion(): int
    {
        return $this->lockVersion;
    }
}
