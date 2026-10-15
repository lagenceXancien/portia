<?php

declare(strict_types=1);

namespace Access\Domain\Entities\Traits;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use User\Domain\Entities\UserEntity;

trait TrashableResource
{
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'deleted_at', nullable: true)]
    private ?DateTimeImmutable $deletedAt = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'deleted_by_user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $deletedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'purge_at', nullable: true)]
    private ?DateTimeImmutable $purgeAt = null;

    public function trash(UserEntity $actor, ?DateTimeImmutable $now = null): self
    {
        $now ??= new DateTimeImmutable();
        $this->deletedAt = $now;
        $this->deletedBy = $actor;
        $this->purgeAt = $now->modify('+30 days');

        return $this;
    }

    public function restore(): self
    {
        $this->deletedAt = null;
        $this->deletedBy = null;
        $this->purgeAt = null;

        return $this;
    }

    public function isTrashed(): bool
    {
        return $this->deletedAt !== null;
    }

    public function getDeletedAt(): ?DateTimeInterface
    {
        return $this->deletedAt;
    }

    public function getDeletedBy(): ?UserEntity
    {
        return $this->deletedBy;
    }

    public function getPurgeAt(): ?DateTimeInterface
    {
        return $this->purgeAt;
    }
}
