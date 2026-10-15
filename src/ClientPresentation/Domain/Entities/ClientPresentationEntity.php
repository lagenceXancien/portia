<?php

declare(strict_types=1);

namespace ClientPresentation\Domain\Entities;

use Access\Domain\Entities\Traits\TrashableResource;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'client_presentation')]
#[ORM\Index(columns: ['workspace_id', 'folder_id', 'updated_at'], name: 'IDX_CLIENT_PRESENTATION_FOLDER_UPDATED')]
#[ORM\Index(columns: ['workspace_id', 'status'], name: 'IDX_CLIENT_PRESENTATION_WORKSPACE_STATUS')]
#[ORM\UniqueConstraint(columns: ['public_token'], name: 'UNIQ_CLIENT_PRESENTATION_PUBLIC_TOKEN')]
#[ORM\HasLifecycleCallbacks]
class ClientPresentationEntity
{
    use TrashableResource;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_DISABLED = 'disabled';

    public const REVIEW_OPEN = 'open';
    public const REVIEW_REQUESTED = 'requested';
    public const REVIEW_APPROVED = 'approved';
    public const REVIEW_CHANGES_REQUESTED = 'changes_requested';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'title')]
    private string $title;

    #[ORM\Column(type: Types::JSON, name: 'content')]
    private array $content;

    #[ORM\Column(type: Types::JSON, name: 'metadata', nullable: true)]
    private ?array $metadata = null;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'status')]
    private string $status = self::STATUS_DRAFT;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'review_status')]
    private string $reviewStatus = self::REVIEW_OPEN;

    #[ORM\Column(type: Types::STRING, length: 96, name: 'public_token', nullable: true)]
    private ?string $publicToken = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'published_at', nullable: true)]
    private ?DateTimeInterface $publishedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'expires_at', nullable: true)]
    private ?DateTimeInterface $expiresAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\ManyToOne(targetEntity: WorkFolderEntity::class)]
    #[ORM\JoinColumn(name: 'folder_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkFolderEntity $folder;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        WorkFolderEntity $folder,
        string $title,
        array $content = []
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->folder = $folder;
        $this->title = trim($title) ?: self::defaultTitle();
        $this->content = $content;
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = new DateTime();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function transferTo(UserEntity $user): self
    {
        if (!$this->workspace->hasUser($user)) {
            throw new \DomainException('The new owner must belong to the resource workspace.');
        }

        $this->user = $user;
        return $this;
    }

    public function getFolder(): WorkFolderEntity
    {
        return $this->folder;
    }

    public function setFolder(WorkFolderEntity $folder): self
    {
        if (!$folder->getWorkspace()->getId()->equals($this->workspace->getId())) {
            throw new \DomainException('Client presentation and work folder must belong to the same workspace.');
        }

        $this->folder = $folder;
        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    /**
     * Written in the creator's language. Outside a request (`__()` does not
     * exist there) the English source is stored.
     */
    private static function defaultTitle(): string
    {
        return function_exists('__') ? __('Client presentation') : 'Client presentation';
    }

    public function setTitle(string $title): self
    {
        $this->title = trim($title) ?: self::defaultTitle();
        return $this;
    }

    public function getContent(): array
    {
        return $this->content;
    }

    public function setContent(array $content): self
    {
        $this->content = $content;
        return $this;
    }

    public function getMetadata(): array
    {
        return $this->metadata ?? [];
    }

    public function setMetadata(?array $metadata): self
    {
        $this->metadata = $metadata;
        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = in_array($status, [
            self::STATUS_DRAFT,
            self::STATUS_PUBLISHED,
            self::STATUS_DISABLED,
        ], true) ? $status : self::STATUS_DRAFT;

        return $this;
    }

    public function getReviewStatus(): string
    {
        return $this->reviewStatus;
    }

    public function setReviewStatus(string $reviewStatus): self
    {
        $this->reviewStatus = in_array($reviewStatus, [
            self::REVIEW_OPEN,
            self::REVIEW_REQUESTED,
            self::REVIEW_APPROVED,
            self::REVIEW_CHANGES_REQUESTED,
        ], true) ? $reviewStatus : self::REVIEW_OPEN;

        return $this;
    }

    public function getPublicToken(): ?string
    {
        return $this->publicToken;
    }

    public function publish(?DateTimeInterface $expiresAt = null): self
    {
        if (!$this->publicToken) {
            $this->publicToken = bin2hex(random_bytes(32));
        }
        $this->status = self::STATUS_PUBLISHED;
        $this->publishedAt = new DateTimeImmutable();
        $this->expiresAt = $expiresAt;

        return $this;
    }

    public function setExpiresAt(?DateTimeInterface $expiresAt): self
    {
        $this->expiresAt = $expiresAt;
        return $this;
    }

    public function disableShare(): self
    {
        $this->status = self::STATUS_DISABLED;
        return $this;
    }

    public function getPublishedAt(): ?DateTimeInterface
    {
        return $this->publishedAt;
    }

    public function getExpiresAt(): ?DateTimeInterface
    {
        return $this->expiresAt;
    }

    public function isPubliclyReadable(): bool
    {
        if ($this->status !== self::STATUS_PUBLISHED || !$this->publicToken) {
            return false;
        }

        return $this->expiresAt === null || $this->expiresAt > new DateTimeImmutable();
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeInterface
    {
        return $this->updatedAt;
    }

    public function touch(): self
    {
        $this->updatedAt = new DateTime();
        return $this;
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
