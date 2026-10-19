<?php

declare(strict_types=1);

namespace Watch\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * Remembers when a reader last caught up with a watch. Scoped per user rather
 * than per workspace: two colleagues sharing a folder do not read at the same
 * rhythm, and "new since your last visit" is only meaningful individually.
 */
#[ORM\Entity]
#[ORM\Table(name: 'watch_read_state')]
#[ORM\UniqueConstraint(columns: ['user_id', 'watch_id'], name: 'UNIQ_WATCH_READ_STATE')]
#[ORM\Index(columns: ['watch_id'], name: 'IDX_WATCH_READ_STATE_WATCH')]
final class WatchReadStateEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\ManyToOne(targetEntity: WatchEntity::class)]
    #[ORM\JoinColumn(name: 'watch_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WatchEntity $watch;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'last_read_at')]
    private DateTimeInterface $lastReadAt;

    public function __construct(UserEntity $user, WatchEntity $watch, ?DateTimeImmutable $readAt = null)
    {
        $this->identifier = new Id();
        $this->user = $user;
        $this->watch = $watch;
        $this->lastReadAt = $readAt ?? new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->identifier;
    }
    public function getUser(): UserEntity
    {
        return $this->user;
    }
    public function getWatch(): WatchEntity
    {
        return $this->watch;
    }
    public function getLastReadAt(): DateTimeInterface
    {
        return $this->lastReadAt;
    }

    /** Never moves backwards: a stale request must not hide fresh signals. */
    public function markRead(?DateTimeImmutable $readAt = null): self
    {
        $readAt ??= new DateTimeImmutable();
        if ($readAt > $this->lastReadAt) {
            $this->lastReadAt = $readAt;
        }
        return $this;
    }
}
