<?php

declare(strict_types=1);

namespace Publication\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Publication\Domain\ValueObjects\SubscriberStatus;
use Shared\Domain\ValueObjects\Id;

#[ORM\Entity]
#[ORM\Table(name: 'publication_subscriber')]
#[ORM\UniqueConstraint(name: 'UNIQ_PUBLICATION_SUBSCRIBER_CONFIRM', columns: ['confirm_token'])]
#[ORM\UniqueConstraint(name: 'UNIQ_PUBLICATION_SUBSCRIBER_UNSUB', columns: ['unsubscribe_token'])]
#[ORM\UniqueConstraint(name: 'UNIQ_PUBLICATION_SUBSCRIBER_SITE_EMAIL', columns: ['site_id', 'email'])]
#[ORM\Index(columns: ['status'], name: 'IDX_PUBLICATION_SUBSCRIBER_STATUS')]
#[ORM\Index(columns: ['confirmed_at'], name: 'IDX_PUBLICATION_SUBSCRIBER_CONFIRMED')]
#[ORM\Index(columns: ['unsubscribed_at'], name: 'IDX_PUBLICATION_SUBSCRIBER_UNSUBSCRIBED')]
#[ORM\HasLifecycleCallbacks]
class PublicationSubscriberEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: PublicationSiteEntity::class)]
    #[ORM\JoinColumn(name: 'site_id', nullable: false, onDelete: 'CASCADE')]
    private PublicationSiteEntity $site;

    #[ORM\Column(type: Types::STRING, name: 'email', length: 255)]
    private string $email;

    #[ORM\Column(type: Types::STRING, enumType: SubscriberStatus::class, name: 'status')]
    private SubscriberStatus $status;

    #[ORM\Column(type: Types::STRING, name: 'source', length: 255, nullable: true)]
    private ?string $source = null;

    #[ORM\Column(type: Types::STRING, name: 'confirm_token', length: 64, nullable: true)]
    private ?string $confirmToken = null;

    #[ORM\Column(type: Types::STRING, name: 'unsubscribe_token', length: 64)]
    private string $unsubscribeToken;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'subscribed_at', nullable: true)]
    private ?DateTimeInterface $subscribedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'confirmed_at', nullable: true)]
    private ?DateTimeInterface $confirmedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'unsubscribed_at', nullable: true)]
    private ?DateTimeInterface $unsubscribedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(PublicationSiteEntity $site, string $email)
    {
        $this->id = new Id();
        $this->site = $site;
        $this->email = mb_strtolower(trim($email));
        $this->status = SubscriberStatus::PENDING;
        $this->confirmToken = bin2hex(random_bytes(24));
        $this->unsubscribeToken = bin2hex(random_bytes(24));
        $this->subscribedAt = new \DateTime();
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getSite(): PublicationSiteEntity
    {
        return $this->site;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): self
    {
        $this->email = mb_strtolower(trim($email));
        return $this;
    }

    public function getStatus(): SubscriberStatus
    {
        return $this->status;
    }

    public function setStatus(SubscriberStatus $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(?string $source): self
    {
        $this->source = $source ? trim($source) : null;
        return $this;
    }

    public function getConfirmToken(): ?string
    {
        return $this->confirmToken;
    }

    public function getUnsubscribeToken(): string
    {
        return $this->unsubscribeToken;
    }

    public function getSubscribedAt(): ?DateTimeInterface
    {
        return $this->subscribedAt;
    }

    public function getConfirmedAt(): ?DateTimeInterface
    {
        return $this->confirmedAt;
    }

    public function getUnsubscribedAt(): ?DateTimeInterface
    {
        return $this->unsubscribedAt;
    }

    public function confirm(DateTimeInterface $at): self
    {
        $this->status = SubscriberStatus::ACTIVE;
        $this->confirmedAt = $at;
        $this->confirmToken = null;
        return $this;
    }

    public function unsubscribe(DateTimeInterface $at): self
    {
        $this->status = SubscriberStatus::UNSUBSCRIBED;
        $this->unsubscribedAt = $at;
        return $this;
    }

    public function reactivate(): self
    {
        $this->status = SubscriberStatus::ACTIVE;
        $this->confirmedAt = $this->confirmedAt ?? new \DateTime();
        $this->unsubscribedAt = null;
        $this->confirmToken = null;
        return $this;
    }

    public function restartConfirmation(): self
    {
        $this->status = SubscriberStatus::PENDING;
        $this->confirmToken = bin2hex(random_bytes(24));
        $this->subscribedAt = new \DateTime();
        $this->confirmedAt = null;
        $this->unsubscribedAt = null;
        return $this;
    }

    public function activateImported(): self
    {
        $this->status = SubscriberStatus::ACTIVE;
        $this->confirmedAt = new \DateTime();
        $this->confirmToken = null;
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
