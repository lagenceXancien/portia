<?php

declare(strict_types=1);

namespace Watch\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Watch\Domain\ValueObjects\WatchFeedbackType;

#[ORM\Entity]
#[ORM\Table(name: 'watch_feedback')]
#[ORM\UniqueConstraint(name: 'UNIQ_WATCH_FEEDBACK_SIGNAL_USER', columns: ['signal_id', 'user_id'])]
#[ORM\Index(columns: ['watch_id', 'created_at'], name: 'IDX_WATCH_FEEDBACK_HISTORY')]
#[ORM\Index(columns: ['alert_id'], name: 'IDX_WATCH_FEEDBACK_ALERT')]
#[ORM\Index(columns: ['user_id'], name: 'IDX_WATCH_FEEDBACK_USER')]
class WatchFeedbackEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\ManyToOne(targetEntity: WatchEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchEntity $watch;

    #[ORM\ManyToOne(targetEntity: WatchSignalEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WatchSignalEntity $signal;

    #[ORM\ManyToOne(targetEntity: WatchAlertEntity::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?WatchAlertEntity $alert;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(type: Types::STRING, length: 24, enumType: WatchFeedbackType::class)]
    private WatchFeedbackType $type;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $comment;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    public function __construct(
        WatchEntity $watch,
        WatchSignalEntity $signal,
        ?WatchAlertEntity $alert,
        UserEntity $user,
        WatchFeedbackType $type,
        ?string $comment = null,
    ) {
        if (!$signal->getWatch()->getId()->equals($watch->getId())) {
            throw new InvalidArgumentException('Feedback signal belongs to another watch.');
        }
        if ($alert !== null && !$alert->getWatch()->getId()->equals($watch->getId())) {
            throw new InvalidArgumentException('Feedback alert belongs to another watch.');
        }
        $this->identifier = new Id();
        $this->watch = $watch;
        $this->signal = $signal;
        $this->alert = $alert;
        $this->user = $user;
        $this->type = $type;
        $this->comment = $comment === null ? null : mb_substr(trim($comment), 0, 2000);
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->identifier;
    }
    public function getWatch(): WatchEntity
    {
        return $this->watch;
    }
    public function getSignal(): WatchSignalEntity
    {
        return $this->signal;
    }
    public function getAlert(): ?WatchAlertEntity
    {
        return $this->alert;
    }
    public function getUser(): UserEntity
    {
        return $this->user;
    }
    public function getType(): WatchFeedbackType
    {
        return $this->type;
    }
    public function getComment(): ?string
    {
        return $this->comment;
    }
    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
