<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Entities;

use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderWorkPriority;
use WorkFolder\Domain\ValueObjects\WorkFolderWorkState;

#[ORM\Entity]
#[ORM\Table(name: 'work_folder_work')]
#[ORM\Index(columns: ['folder_id', 'state'], name: 'IDX_WORK_FOLDER_WORK_FOLDER_STATE')]
#[ORM\Index(columns: ['folder_id', 'due_at'], name: 'IDX_WORK_FOLDER_WORK_FOLDER_DUE')]
#[ORM\Index(columns: ['folder_id'], name: 'IDX_WORK_FOLDER_WORK_FOLDER')]
#[ORM\Index(columns: ['user_id'], name: 'IDX_WORK_FOLDER_WORK_USER')]
#[ORM\Index(columns: ['artifact_item_id'], name: 'IDX_WORK_FOLDER_WORK_ARTIFACT')]
#[ORM\HasLifecycleCallbacks]
class WorkFolderWorkEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'title')]
    private string $title;

    #[ORM\Column(type: Types::TEXT, name: 'description', nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: WorkFolderWorkState::class, name: 'state')]
    private WorkFolderWorkState $state;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: WorkFolderWorkPriority::class, name: 'priority')]
    private WorkFolderWorkPriority $priority;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'due_at', nullable: true)]
    private ?DateTimeInterface $dueAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'starts_at', nullable: true)]
    private ?DateTimeInterface $startsAt = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'ends_at', nullable: true)]
    private ?DateTimeInterface $endsAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkFolderEntity::class, inversedBy: 'works')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkFolderEntity $folder;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $user = null;

    #[ORM\ManyToOne(targetEntity: WorkFolderItemEntity::class)]
    #[ORM\JoinColumn(name: 'artifact_item_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?WorkFolderItemEntity $artifactItem = null;

    public function __construct(
        WorkFolderEntity $folder,
        string $title,
        ?UserEntity $user = null
    ) {
        $this->id = new Id();
        $this->folder = $folder;
        $this->title = trim($title);
        $this->user = $user;
        $this->state = WorkFolderWorkState::TODO;
        $this->priority = WorkFolderWorkPriority::NORMAL;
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

    public function getState(): WorkFolderWorkState
    {
        return $this->state;
    }

    public function setState(WorkFolderWorkState $state): self
    {
        $this->state = $state;
        return $this;
    }

    public function getPriority(): WorkFolderWorkPriority
    {
        return $this->priority;
    }

    public function setPriority(WorkFolderWorkPriority $priority): self
    {
        $this->priority = $priority;
        return $this;
    }

    public function getDueAt(): ?DateTimeInterface
    {
        return $this->dueAt;
    }

    public function setDueAt(?DateTimeInterface $dueAt): self
    {
        $this->dueAt = $dueAt;
        return $this;
    }

    public function getStartsAt(): ?DateTimeInterface
    {
        return $this->startsAt;
    }

    public function setStartsAt(?DateTimeInterface $startsAt): self
    {
        $this->startsAt = $startsAt;
        return $this;
    }

    public function getEndsAt(): ?DateTimeInterface
    {
        return $this->endsAt;
    }

    public function setEndsAt(?DateTimeInterface $endsAt): self
    {
        $this->endsAt = $endsAt;
        return $this;
    }

    public function getArtifactItem(): ?WorkFolderItemEntity
    {
        return $this->artifactItem;
    }

    public function setArtifactItem(?WorkFolderItemEntity $artifactItem): self
    {
        $this->artifactItem = $artifactItem;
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
