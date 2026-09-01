<?php

declare(strict_types=1);

namespace VisualStudio\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'visual_studio_project')]
#[ORM\Index(columns: ['workspace_id', 'user_id', 'updated_at'], name: 'IDX_VISUAL_STUDIO_PROJECT_WORKSPACE_USER_UPDATED')]
#[ORM\Index(columns: ['workspace_id', 'status'], name: 'IDX_VISUAL_STUDIO_PROJECT_WORKSPACE_STATUS')]
#[ORM\HasLifecycleCallbacks]
class VisualStudioProjectEntity
{
    public const STATUS_ACTIVE = 'active';
    public const STATUS_ARCHIVED = 'archived';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'title')]
    private string $title;

    #[ORM\Column(type: Types::JSON, name: 'flow')]
    private array $flow;

    #[ORM\Column(type: Types::JSON, name: 'metadata', nullable: true)]
    private ?array $metadata = null;

    #[ORM\Column(type: Types::INTEGER, name: 'schema_version')]
    private int $schemaVersion = 1;

    #[ORM\Column(type: Types::STRING, length: 32, name: 'status')]
    private string $status = self::STATUS_ACTIVE;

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

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $title,
        array $flow = []
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->title = trim($title) ?: 'Untitled flow';
        $this->flow = $flow;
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

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = trim($title) ?: 'Untitled flow';
        return $this;
    }

    public function getFlow(): array
    {
        return $this->flow;
    }

    public function setFlow(array $flow): self
    {
        $this->flow = $flow;
        return $this;
    }

    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    public function setMetadata(?array $metadata): self
    {
        $this->metadata = $metadata;
        return $this;
    }

    public function getSchemaVersion(): int
    {
        return $this->schemaVersion;
    }

    public function setSchemaVersion(int $schemaVersion): self
    {
        $this->schemaVersion = max(1, $schemaVersion);
        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = in_array($status, [self::STATUS_ACTIVE, self::STATUS_ARCHIVED], true)
            ? $status
            : self::STATUS_ACTIVE;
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

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
