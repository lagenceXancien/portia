<?php

declare(strict_types=1);

namespace Publication\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Publication\Domain\ValueObjects\SendRecipientStatus;
use Shared\Domain\ValueObjects\Id;

#[ORM\Entity]
#[ORM\Table(name: 'publication_send_recipient')]
#[ORM\UniqueConstraint(name: 'UNIQ_PUBLICATION_SEND_RECIPIENT_PAIR', columns: ['send_id', 'subscriber_id'])]
#[ORM\Index(columns: ['subscriber_id'], name: 'FK_PUBLICATION_SEND_RECIPIENT_SUBSCRIBER')]
#[ORM\Index(columns: ['status'], name: 'IDX_PUBLICATION_SEND_RECIPIENT_STATUS')]
#[ORM\Index(columns: ['sent_at'], name: 'IDX_PUBLICATION_SEND_RECIPIENT_SENT')]
#[ORM\HasLifecycleCallbacks]
class PublicationSendRecipientEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: PublicationSendEntity::class)]
    #[ORM\JoinColumn(name: 'send_id', nullable: false, onDelete: 'CASCADE')]
    private PublicationSendEntity $send;

    #[ORM\ManyToOne(targetEntity: PublicationSubscriberEntity::class)]
    #[ORM\JoinColumn(name: 'subscriber_id', nullable: false, onDelete: 'CASCADE')]
    private PublicationSubscriberEntity $subscriber;

    #[ORM\Column(type: Types::STRING, enumType: SendRecipientStatus::class, name: 'status')]
    private SendRecipientStatus $status;

    #[ORM\Column(type: Types::TEXT, name: 'error_message', length: 65535, nullable: true)]
    private ?string $errorMessage = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'sent_at', nullable: true)]
    private ?DateTimeInterface $sentAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(PublicationSendEntity $send, PublicationSubscriberEntity $subscriber)
    {
        $this->id = new Id();
        $this->send = $send;
        $this->subscriber = $subscriber;
        $this->status = SendRecipientStatus::QUEUED;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getSend(): PublicationSendEntity
    {
        return $this->send;
    }

    public function getSubscriber(): PublicationSubscriberEntity
    {
        return $this->subscriber;
    }

    public function getStatus(): SendRecipientStatus
    {
        return $this->status;
    }

    public function markSent(DateTimeInterface $at): self
    {
        $this->status = SendRecipientStatus::SENT;
        $this->sentAt = $at;
        $this->errorMessage = null;
        return $this;
    }

    public function markFailed(string $errorMessage): self
    {
        $this->status = SendRecipientStatus::FAILED;
        $this->errorMessage = $errorMessage;
        return $this;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function getSentAt(): ?DateTimeInterface
    {
        return $this->sentAt;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    #[ORM\PrePersist]
    public function prePersist(): void
    {
        $this->createdAt = new DateTimeImmutable();
    }

    #[ORM\PrePersist]
    #[ORM\PreUpdate]
    public function touch(): void
    {
        $this->updatedAt = new \DateTime();
    }
}
