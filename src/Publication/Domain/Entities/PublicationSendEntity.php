<?php

declare(strict_types=1);

namespace Publication\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Publication\Domain\ValueObjects\SendStatus;
use Shared\Domain\ValueObjects\Id;

#[ORM\Entity]
#[ORM\Table(name: 'publication_send')]
#[ORM\Index(columns: ['post_id'], name: 'IDX_PUBLICATION_SEND_POST')]
#[ORM\Index(columns: ['status'], name: 'IDX_PUBLICATION_SEND_STATUS')]
#[ORM\Index(columns: ['scheduled_at'], name: 'IDX_PUBLICATION_SEND_SCHEDULED')]
#[ORM\HasLifecycleCallbacks]
class PublicationSendEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: PublicationPostEntity::class)]
    #[ORM\JoinColumn(name: 'post_id', nullable: false, onDelete: 'CASCADE')]
    private PublicationPostEntity $post;

    #[ORM\Column(type: Types::STRING, enumType: SendStatus::class, name: 'status')]
    private SendStatus $status;

    #[ORM\Column(type: Types::INTEGER, name: 'recipients_count', options: ['default' => 0])]
    private int $recipientsCount = 0;

    #[ORM\Column(type: Types::INTEGER, name: 'sent_count', options: ['default' => 0])]
    private int $sentCount = 0;

    #[ORM\Column(type: Types::INTEGER, name: 'failed_count', options: ['default' => 0])]
    private int $failedCount = 0;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'scheduled_at', nullable: true)]
    private ?DateTimeInterface $scheduledAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'started_at', nullable: true)]
    private ?DateTimeInterface $startedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'completed_at', nullable: true)]
    private ?DateTimeInterface $completedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(PublicationPostEntity $post)
    {
        $this->id = new Id();
        $this->post = $post;
        $this->status = SendStatus::QUEUED;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getPost(): PublicationPostEntity
    {
        return $this->post;
    }

    public function getStatus(): SendStatus
    {
        return $this->status;
    }

    public function setStatus(SendStatus $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function getRecipientsCount(): int
    {
        return $this->recipientsCount;
    }

    public function setRecipientsCount(int $recipientsCount): self
    {
        $this->recipientsCount = max(0, $recipientsCount);
        return $this;
    }

    public function getSentCount(): int
    {
        return $this->sentCount;
    }

    public function incrementSentCount(): self
    {
        $this->sentCount++;
        return $this;
    }

    public function getFailedCount(): int
    {
        return $this->failedCount;
    }

    public function incrementFailedCount(): self
    {
        $this->failedCount++;
        return $this;
    }

    public function getScheduledAt(): ?DateTimeInterface
    {
        return $this->scheduledAt;
    }

    public function setScheduledAt(?DateTimeInterface $scheduledAt): self
    {
        $this->scheduledAt = $scheduledAt;
        return $this;
    }

    public function getStartedAt(): ?DateTimeInterface
    {
        return $this->startedAt;
    }

    public function start(DateTimeInterface $at): self
    {
        $this->status = SendStatus::SENDING;
        $this->startedAt = $this->startedAt ?? $at;
        return $this;
    }

    public function getCompletedAt(): ?DateTimeInterface
    {
        return $this->completedAt;
    }

    public function complete(DateTimeInterface $at, bool $hasFailures): self
    {
        $this->completedAt = $at;
        $this->status = $hasFailures ? SendStatus::PARTIAL : SendStatus::COMPLETED;
        return $this;
    }

    public function fail(DateTimeInterface $at): self
    {
        $this->completedAt = $at;
        $this->status = SendStatus::FAILED;
        return $this;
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
