<?php

declare(strict_types=1);

namespace Publication\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;

#[ORM\Entity]
#[ORM\Table(name: 'publication_site')]
#[ORM\HasLifecycleCallbacks]
class PublicationSiteEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, name: 'title', length: 255)]
    private string $title;

    #[ORM\Column(type: Types::TEXT, name: 'description', length: 65535, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::TEXT, name: 'logo_url', length: 65535, nullable: true)]
    private ?string $logoUrl = null;

    #[ORM\Column(type: Types::STRING, name: 'sender_name', length: 255, nullable: true)]
    private ?string $senderName = null;

    #[ORM\Column(type: Types::STRING, name: 'sender_email', length: 255, nullable: true)]
    private ?string $senderEmail = null;

    #[ORM\Column(type: Types::STRING, name: 'reply_to_email', length: 255, nullable: true)]
    private ?string $replyToEmail = null;

    #[ORM\Column(type: Types::TEXT, name: 'footer_text', length: 65535, nullable: true)]
    private ?string $footerText = null;

    #[ORM\Column(type: Types::TEXT, name: 'consent_text', length: 65535, nullable: true)]
    private ?string $consentText = null;

    #[ORM\Column(type: Types::BOOLEAN, name: 'double_opt_in', options: ['default' => true])]
    private bool $doubleOptIn = true;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(string $title = 'Avatawork')
    {
        $this->id = new Id();
        $this->title = $title;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = trim($title);
        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description ? trim($description) : null;
        return $this;
    }

    public function getLogoUrl(): ?string
    {
        return $this->logoUrl;
    }

    public function setLogoUrl(?string $logoUrl): self
    {
        $this->logoUrl = $logoUrl ? trim($logoUrl) : null;
        return $this;
    }

    public function getSenderName(): ?string
    {
        return $this->senderName;
    }

    public function setSenderName(?string $senderName): self
    {
        $this->senderName = $senderName ? trim($senderName) : null;
        return $this;
    }

    public function getSenderEmail(): ?string
    {
        return $this->senderEmail;
    }

    public function setSenderEmail(?string $senderEmail): self
    {
        $this->senderEmail = $senderEmail ? trim($senderEmail) : null;
        return $this;
    }

    public function getReplyToEmail(): ?string
    {
        return $this->replyToEmail;
    }

    public function setReplyToEmail(?string $replyToEmail): self
    {
        $this->replyToEmail = $replyToEmail ? trim($replyToEmail) : null;
        return $this;
    }

    public function getFooterText(): ?string
    {
        return $this->footerText;
    }

    public function setFooterText(?string $footerText): self
    {
        $this->footerText = $footerText ? trim($footerText) : null;
        return $this;
    }

    public function getConsentText(): ?string
    {
        return $this->consentText;
    }

    public function setConsentText(?string $consentText): self
    {
        $this->consentText = $consentText ? trim($consentText) : null;
        return $this;
    }

    public function isDoubleOptIn(): bool
    {
        return $this->doubleOptIn;
    }

    public function setDoubleOptIn(bool $doubleOptIn): self
    {
        $this->doubleOptIn = $doubleOptIn;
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
