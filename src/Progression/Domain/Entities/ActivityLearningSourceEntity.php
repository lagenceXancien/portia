<?php

declare(strict_types=1);

namespace Progression\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Progression\Domain\ValueObjects\ActivityLearningSourceType;
use Progression\Domain\ValueObjects\SensitivityLevel;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'activity_learning_sources')]
#[ORM\Index(columns: ['workspace_id', 'user_id', 'source_type'], name: 'IDX_ACTIVITY_LEARNING_SOURCES_WORKSPACE_USER_TYPE')]
#[ORM\Index(columns: ['workspace_id', 'user_id', 'created_at'], name: 'IDX_ACTIVITY_LEARNING_SOURCES_WORKSPACE_USER_CREATED')]
#[ORM\Index(columns: ['source_type', 'source_id'], name: 'IDX_ACTIVITY_LEARNING_SOURCES_SOURCE')]
class ActivityLearningSourceEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 64, enumType: ActivityLearningSourceType::class, name: 'source_type')]
    private ActivityLearningSourceType $sourceType;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'source_id', nullable: true)]
    private ?string $sourceId = null;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'source_title', nullable: true)]
    private ?string $sourceTitle = null;

    #[ORM\Column(type: Types::TEXT, name: 'source_text')]
    private string $sourceText;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: SensitivityLevel::class, name: 'sensitivity_level')]
    private SensitivityLevel $sensitivityLevel;

    #[ORM\Column(type: Types::JSON, name: 'metadata', nullable: true)]
    private ?array $metadata = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    public function __construct(
        WorkspaceEntity $workspace,
        UserEntity $user,
        ActivityLearningSourceType $sourceType,
        string $sourceText,
        ?string $sourceId = null
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->user = $user;
        $this->sourceType = $sourceType;
        $this->sourceText = trim($sourceText);
        $this->sourceId = $sourceId ? trim($sourceId) : null;
        $this->sensitivityLevel = SensitivityLevel::NORMAL;
        $this->createdAt = new DateTimeImmutable();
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

    public function getSourceType(): ActivityLearningSourceType
    {
        return $this->sourceType;
    }

    public function getSourceId(): ?string
    {
        return $this->sourceId;
    }

    public function getSourceTitle(): ?string
    {
        return $this->sourceTitle;
    }

    public function setSourceTitle(?string $sourceTitle): self
    {
        $this->sourceTitle = $sourceTitle ? trim($sourceTitle) : null;
        return $this;
    }

    public function getSourceText(): string
    {
        return $this->sourceText;
    }

    public function setSourceText(string $sourceText): self
    {
        $this->sourceText = trim($sourceText);
        return $this;
    }

    public function getSensitivityLevel(): SensitivityLevel
    {
        return $this->sensitivityLevel;
    }

    public function setSensitivityLevel(SensitivityLevel $sensitivityLevel): self
    {
        $this->sensitivityLevel = $sensitivityLevel;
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

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
