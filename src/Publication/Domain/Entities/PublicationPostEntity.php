<?php

declare(strict_types=1);

namespace Publication\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Publication\Domain\ValueObjects\ContentFormat;
use Publication\Domain\ValueObjects\DeliveryMode;
use Publication\Domain\ValueObjects\PostStatus;
use Publication\Domain\ValueObjects\PostType;
use Shared\Domain\ValueObjects\Id;

#[ORM\Entity]
#[ORM\Table(name: 'publication_post')]
#[ORM\UniqueConstraint(name: 'UNIQ_PUBLICATION_POST_SLUG', columns: ['slug'])]
#[ORM\Index(columns: ['site_id'], name: 'IDX_PUBLICATION_POST_SITE')]
#[ORM\Index(columns: ['status'], name: 'IDX_PUBLICATION_POST_STATUS')]
#[ORM\Index(columns: ['post_type'], name: 'IDX_PUBLICATION_POST_TYPE')]
#[ORM\Index(columns: ['published_at'], name: 'IDX_PUBLICATION_POST_PUBLISHED')]
#[ORM\Index(columns: ['scheduled_at'], name: 'IDX_PUBLICATION_POST_SCHEDULED')]
#[ORM\HasLifecycleCallbacks]
class PublicationPostEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: PublicationSiteEntity::class)]
    #[ORM\JoinColumn(name: 'site_id', nullable: false, onDelete: 'CASCADE')]
    private PublicationSiteEntity $site;

    #[ORM\Column(type: Types::STRING, name: 'title', length: 255)]
    private string $title;

    #[ORM\Column(type: Types::STRING, name: 'subtitle', length: 255, nullable: true)]
    private ?string $subtitle = null;

    #[ORM\Column(type: Types::STRING, name: 'slug', length: 255)]
    private string $slug = '';

    #[ORM\Column(type: Types::TEXT, name: 'excerpt', length: 65535, nullable: true)]
    private ?string $excerpt = null;

    #[ORM\Column(type: Types::TEXT, name: 'cover_image_url', length: 65535, nullable: true)]
    private ?string $coverImageUrl = null;

    #[ORM\Column(type: Types::TEXT, name: 'cover_image_path', length: 65535, nullable: true)]
    private ?string $coverImagePath = null;

    #[ORM\Column(type: Types::TEXT, name: 'body_markdown', length: 65535)]
    private string $bodyMarkdown = '';

    #[ORM\Column(type: Types::TEXT, name: 'body_json', nullable: true)]
    private ?string $bodyJson = null;

    #[ORM\Column(type: Types::TEXT, name: 'body_html', length: 65535)]
    private string $bodyHtml = '';

    #[ORM\Column(type: Types::TEXT, name: 'body_text', length: 65535)]
    private string $bodyText = '';

    #[ORM\Column(
        type: Types::STRING,
        length: 32,
        enumType: ContentFormat::class,
        name: 'content_format',
        options: ['default' => 'markdown']
    )]
    private ContentFormat $contentFormat;

    #[ORM\Column(type: Types::STRING, enumType: PostType::class, name: 'post_type')]
    private PostType $postType;

    #[ORM\Column(type: Types::STRING, enumType: DeliveryMode::class, name: 'delivery_mode')]
    private DeliveryMode $deliveryMode;

    #[ORM\Column(type: Types::STRING, enumType: PostStatus::class, name: 'status')]
    private PostStatus $status;

    #[ORM\Column(type: Types::STRING, name: 'email_subject', length: 255, nullable: true)]
    private ?string $emailSubject = null;

    #[ORM\Column(type: Types::STRING, name: 'email_preheader', length: 255, nullable: true)]
    private ?string $emailPreheader = null;

    #[ORM\Column(type: Types::STRING, name: 'seo_title', length: 255, nullable: true)]
    private ?string $seoTitle = null;

    #[ORM\Column(type: Types::TEXT, name: 'seo_description', length: 65535, nullable: true)]
    private ?string $seoDescription = null;

    #[ORM\Column(type: Types::INTEGER, name: 'view_count', options: ['default' => 0])]
    private int $viewCount = 0;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'published_at', nullable: true)]
    private ?DateTimeInterface $publishedAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'scheduled_at', nullable: true)]
    private ?DateTimeInterface $scheduledAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    public function __construct(
        PublicationSiteEntity $site,
        string $title = '',
        PostType $type = PostType::ARTICLE
    ) {
        $this->id = new Id();
        $this->site = $site;
        $this->title = $title;
        $this->postType = $type;
        $this->deliveryMode = DeliveryMode::WEB;
        $this->contentFormat = ContentFormat::MARKDOWN;
        $this->status = PostStatus::DRAFT;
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

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = trim($title);
        return $this;
    }

    public function getSubtitle(): ?string
    {
        return $this->subtitle;
    }

    public function setSubtitle(?string $subtitle): self
    {
        $this->subtitle = $subtitle ? trim($subtitle) : null;
        return $this;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): self
    {
        $this->slug = trim($slug);
        return $this;
    }

    public function getExcerpt(): ?string
    {
        return $this->excerpt;
    }

    public function setExcerpt(?string $excerpt): self
    {
        $this->excerpt = $excerpt ? trim($excerpt) : null;
        return $this;
    }

    public function getCoverImageUrl(): ?string
    {
        return $this->coverImageUrl;
    }

    public function setCoverImageUrl(?string $coverImageUrl): self
    {
        $this->coverImageUrl = $coverImageUrl ? trim($coverImageUrl) : null;
        return $this;
    }

    public function getCoverImagePath(): ?string
    {
        return $this->coverImagePath;
    }

    public function setCoverImagePath(?string $coverImagePath): self
    {
        $this->coverImagePath = $coverImagePath ? trim($coverImagePath) : null;
        return $this;
    }

    public function getCoverImage(): ?string
    {
        return $this->coverImagePath ?: $this->coverImageUrl;
    }

    public function getBodyMarkdown(): string
    {
        return $this->bodyMarkdown;
    }

    public function getBodyJson(): ?string
    {
        return $this->bodyJson;
    }

    public function setBodyJson(?string $bodyJson): self
    {
        $this->bodyJson = $bodyJson ? trim($bodyJson) : null;
        return $this;
    }

    public function getBodyHtml(): string
    {
        return $this->bodyHtml;
    }

    public function getBodyText(): string
    {
        return $this->bodyText;
    }

    public function setBody(string $markdown, string $html, string $text): self
    {
        $this->bodyMarkdown = $markdown;
        $this->bodyHtml = $html;
        $this->bodyText = $text;
        return $this;
    }

    public function getContentFormat(): ContentFormat
    {
        return $this->contentFormat;
    }

    public function setContentFormat(ContentFormat $contentFormat): self
    {
        $this->contentFormat = $contentFormat;
        return $this;
    }

    public function getPostType(): PostType
    {
        return $this->postType;
    }

    public function setPostType(PostType $postType): self
    {
        $this->postType = $postType;
        return $this;
    }

    public function getDeliveryMode(): DeliveryMode
    {
        return $this->deliveryMode;
    }

    public function setDeliveryMode(DeliveryMode $deliveryMode): self
    {
        $this->deliveryMode = $deliveryMode;
        return $this;
    }

    public function getStatus(): PostStatus
    {
        return $this->status;
    }

    public function setStatus(PostStatus $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function getEmailSubject(): ?string
    {
        return $this->emailSubject;
    }

    public function setEmailSubject(?string $emailSubject): self
    {
        $this->emailSubject = $emailSubject ? trim($emailSubject) : null;
        return $this;
    }

    public function getEmailPreheader(): ?string
    {
        return $this->emailPreheader;
    }

    public function setEmailPreheader(?string $emailPreheader): self
    {
        $this->emailPreheader = $emailPreheader ? trim($emailPreheader) : null;
        return $this;
    }

    public function getSeoTitle(): ?string
    {
        return $this->seoTitle;
    }

    public function setSeoTitle(?string $seoTitle): self
    {
        $this->seoTitle = $seoTitle ? trim($seoTitle) : null;
        return $this;
    }

    public function getSeoDescription(): ?string
    {
        return $this->seoDescription;
    }

    public function setSeoDescription(?string $seoDescription): self
    {
        $this->seoDescription = $seoDescription ? trim($seoDescription) : null;
        return $this;
    }

    public function getViewCount(): int
    {
        return $this->viewCount;
    }

    public function incrementViewCount(): self
    {
        $this->viewCount++;
        return $this;
    }

    public function getPublishedAt(): ?DateTimeInterface
    {
        return $this->publishedAt;
    }

    public function setPublishedAt(?DateTimeInterface $publishedAt): self
    {
        $this->publishedAt = $publishedAt;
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

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function publish(DateTimeInterface $now): self
    {
        $this->status = PostStatus::PUBLISHED;
        $this->publishedAt = $now;
        return $this;
    }

    public function schedule(DateTimeInterface $scheduledAt): self
    {
        $this->status = PostStatus::SCHEDULED;
        $this->scheduledAt = $scheduledAt;
        return $this;
    }

    public function archive(): self
    {
        $this->status = PostStatus::ARCHIVED;
        return $this;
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
