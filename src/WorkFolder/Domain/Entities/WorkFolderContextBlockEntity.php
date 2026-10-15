<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'work_folder_context_block')]
#[ORM\UniqueConstraint(name: 'UNIQ_WORK_FOLDER_CONTEXT_BLOCK_SOURCE_KEY', columns: ['source_key'])]
#[ORM\Index(columns: ['workspace_id'], name: 'IDX_WORK_FOLDER_CONTEXT_BLOCK_WORKSPACE')]
#[ORM\Index(columns: ['folder_id'], name: 'IDX_WORK_FOLDER_CONTEXT_BLOCK_FOLDER')]
#[ORM\Index(columns: ['source_type'], name: 'IDX_WORK_FOLDER_CONTEXT_BLOCK_SOURCE_TYPE')]
#[ORM\Index(columns: ['content_hash'], name: 'IDX_WORK_FOLDER_CONTEXT_BLOCK_HASH')]
class WorkFolderContextBlockEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: WorkFolderEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkFolderEntity $folder;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'source_type')]
    private string $sourceType;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'source_id', nullable: true)]
    private ?string $sourceId;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'source_key')]
    private string $sourceKey;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'title')]
    private string $title;

    #[ORM\Column(type: Types::TEXT, name: 'content')]
    private string $content;

    #[ORM\Column(type: Types::JSON, name: 'metadata', nullable: true)]
    private ?array $metadata;

    #[ORM\Column(type: Types::STRING, length: 64, name: 'content_hash')]
    private string $contentHash;

    #[ORM\Column(type: Types::FLOAT, name: 'importance')]
    private float $importance;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'source_updated_at', nullable: true)]
    private ?DateTimeInterface $sourceUpdatedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'indexed_at')]
    private DateTimeInterface $indexedAt;

    public function __construct(
        WorkspaceEntity $workspace,
        WorkFolderEntity $folder,
        string $sourceType,
        ?string $sourceId,
        string $sourceKey,
        string $title,
        string $content,
        ?array $metadata,
        string $contentHash,
        float $importance,
        ?DateTimeInterface $sourceUpdatedAt = null,
        ?Id $id = null,
    ) {
        $this->id = $id ?? new Id();
        $this->workspace = $workspace;
        $this->folder = $folder;
        $this->update(
            $sourceType,
            $sourceId,
            $sourceKey,
            $title,
            $content,
            $metadata,
            $contentHash,
            $importance,
            $sourceUpdatedAt
        );
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getFolder(): WorkFolderEntity
    {
        return $this->folder;
    }

    public function getSourceType(): string
    {
        return $this->sourceType;
    }

    public function getSourceId(): ?string
    {
        return $this->sourceId;
    }

    public function getSourceKey(): string
    {
        return $this->sourceKey;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getMetadata(): ?array
    {
        return $this->metadata;
    }

    public function getContentHash(): string
    {
        return $this->contentHash;
    }

    public function getImportance(): float
    {
        return $this->importance;
    }

    public function getSourceUpdatedAt(): ?DateTimeInterface
    {
        return $this->sourceUpdatedAt;
    }

    public function getIndexedAt(): DateTimeInterface
    {
        return $this->indexedAt;
    }

    public function update(
        string $sourceType,
        ?string $sourceId,
        string $sourceKey,
        string $title,
        string $content,
        ?array $metadata,
        string $contentHash,
        float $importance,
        ?DateTimeInterface $sourceUpdatedAt = null
    ): self {
        $this->sourceType = trim($sourceType);
        $this->sourceId = $sourceId ? trim($sourceId) : null;
        $this->sourceKey = trim($sourceKey);
        $this->title = mb_substr(trim($title), 0, 255);
        $this->content = trim($content);
        $this->metadata = $metadata;
        $this->contentHash = $contentHash;
        $this->importance = $importance;
        $this->sourceUpdatedAt = $sourceUpdatedAt
            ? DateTimeImmutable::createFromInterface($sourceUpdatedAt)
            : null;
        $this->indexedAt = new DateTimeImmutable();

        return $this;
    }
}
