<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Entities;

use Access\Domain\ValueObjects\LinkShareMode;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\UuidInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

#[ORM\Entity]
#[ORM\Table(name: 'work_folder_link')]
#[ORM\Index(columns: ['folder_id', 'type'], name: 'IDX_WORK_FOLDER_LINK_FOLDER_TYPE')]
#[ORM\Index(columns: ['folder_id'], name: 'IDX_WORK_FOLDER_LINK_FOLDER')]
#[ORM\Index(columns: ['resource_id'], name: 'IDX_WORK_FOLDER_LINK_RESOURCE')]
#[ORM\Index(columns: ['user_id'], name: 'IDX_WORK_FOLDER_LINK_USER')]
#[ORM\HasLifecycleCallbacks]
class WorkFolderLinkEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: WorkFolderLinkType::class, name: 'type')]
    private WorkFolderLinkType $type;

    #[ORM\Column(type: 'uuid_binary', name: 'resource_id')]
    private UuidInterface $resourceId;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'title', nullable: true)]
    private ?string $title = null;

    #[ORM\Column(type: Types::JSON, name: 'metadata', nullable: true)]
    private ?array $metadata = null;

    #[ORM\Column(type: Types::STRING, length: 24, enumType: LinkShareMode::class, name: 'share_mode')]
    private LinkShareMode $shareMode = LinkShareMode::LOCKED;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkFolderEntity::class, inversedBy: 'links')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkFolderEntity $folder;

    #[ORM\ManyToOne(targetEntity: WorkFolderTaskEntity::class)]
    #[ORM\JoinColumn(name: 'task_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?WorkFolderTaskEntity $task = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $user = null;

    public function __construct(
        WorkFolderEntity $folder,
        WorkFolderLinkType $type,
        Id $resourceId,
        ?UserEntity $user = null
    ) {
        $this->id = new Id();
        $this->folder = $folder;
        $this->type = $type;
        $this->resourceId = $resourceId->getValue();
        $this->user = $user;
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getFolder(): WorkFolderEntity
    {
        return $this->folder;
    }

    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    public function getTask(): ?WorkFolderTaskEntity
    {
        return $this->task;
    }

    public function setTask(?WorkFolderTaskEntity $task): self
    {
        $this->task = $task;
        return $this;
    }

    public function getType(): WorkFolderLinkType
    {
        return $this->type;
    }

    public function setType(WorkFolderLinkType $type): self
    {
        $this->type = $type;
        return $this;
    }

    public function getResourceId(): Id
    {
        return new Id($this->resourceId->toString());
    }

    public function setResourceId(Id $resourceId): self
    {
        $this->resourceId = $resourceId->getValue();
        return $this;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): self
    {
        $this->title = $title ? trim($title) : null;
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

    public function getShareMode(): LinkShareMode
    {
        return $this->shareMode;
    }

    public function setShareMode(LinkShareMode $shareMode): self
    {
        $this->shareMode = $shareMode;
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
