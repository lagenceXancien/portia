<?php

declare(strict_types=1);

namespace WorkFolder\Domain\Entities;

use Access\Domain\Entities\Traits\TrashableResource;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Traversable;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'work_folder')]
#[ORM\Index(columns: ['workspace_id', 'type'], name: 'IDX_WORK_FOLDER_WORKSPACE_TYPE')]
#[ORM\Index(columns: ['workspace_id', 'status'], name: 'IDX_WORK_FOLDER_WORKSPACE_STATUS')]
#[ORM\Index(columns: ['workspace_id', 'name'], name: 'IDX_WORK_FOLDER_WORKSPACE_NAME')]
#[ORM\Index(columns: ['workspace_id', 'created_at'], name: 'IDX_WORK_FOLDER_WORKSPACE_CREATED')]
#[ORM\Index(columns: ['workspace_id', 'updated_at'], name: 'IDX_WORK_FOLDER_WORKSPACE_UPDATED')]
#[ORM\Index(columns: ['parent_id'], name: 'IDX_WORK_FOLDER_PARENT')]
#[ORM\Index(columns: ['owner_user_id'], name: 'IDX_WORK_FOLDER_OWNER')]
#[ORM\HasLifecycleCallbacks]
class WorkFolderEntity
{
    use TrashableResource;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'name')]
    private string $name;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: WorkFolderType::class, name: 'type')]
    private WorkFolderType $type;

    #[ORM\Column(type: Types::STRING, length: 32, enumType: WorkFolderStatus::class, name: 'status')]
    private WorkFolderStatus $status;

    #[ORM\Column(type: Types::TEXT, name: 'summary', nullable: true)]
    private ?string $summary = null;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'client_website', nullable: true)]
    private ?string $clientWebsite = null;

    #[ORM\Column(type: Types::STRING, length: 255, name: 'client_industry', nullable: true)]
    private ?string $clientIndustry = null;

    #[ORM\Column(type: Types::TEXT, name: 'client_primary_need', nullable: true)]
    private ?string $clientPrimaryNeed = null;

    /** The client's brand kit, as JSON (t13, WorkFolderBrandKit). */
    #[ORM\Column(type: Types::TEXT, name: 'client_brand_kit', nullable: true)]
    private ?string $clientBrandKit = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'owner_user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $owner = null;

    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'children')]
    #[ORM\JoinColumn(name: 'parent_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?self $parent = null;

    /** @var Collection<int,self> */
    #[ORM\OneToMany(targetEntity: self::class, mappedBy: 'parent')]
    private Collection $children;

    /** @var Collection<int,WorkFolderItemEntity> */
    #[ORM\OneToMany(targetEntity: WorkFolderItemEntity::class, mappedBy: 'folder', cascade: ['persist', 'remove'])]
    private Collection $items;

    /** @var Collection<int,WorkFolderLinkEntity> */
    #[ORM\OneToMany(targetEntity: WorkFolderLinkEntity::class, mappedBy: 'folder', cascade: ['persist', 'remove'])]
    private Collection $links;

    /** @var Collection<int,WorkFolderWorkEntity> */
    #[ORM\OneToMany(targetEntity: WorkFolderWorkEntity::class, mappedBy: 'folder', cascade: ['persist', 'remove'])]
    private Collection $works;

    /** @var Collection<int,WorkFolderTaskEntity> */
    #[ORM\OneToMany(targetEntity: WorkFolderTaskEntity::class, mappedBy: 'folder', cascade: ['persist', 'remove'])]
    private Collection $tasks;

    public function __construct(
        WorkspaceEntity $workspace,
        WorkFolderType $type,
        string $name,
        ?UserEntity $owner = null
    ) {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->type = $type;
        $this->name = trim($name);
        $this->owner = $owner;
        $this->status = WorkFolderStatus::ACTIVE;
        $this->createdAt = new DateTimeImmutable();
        $this->children = new ArrayCollection();
        $this->items = new ArrayCollection();
        $this->links = new ArrayCollection();
        $this->works = new ArrayCollection();
        $this->tasks = new ArrayCollection();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getOwner(): ?UserEntity
    {
        return $this->owner;
    }

    public function setOwner(?UserEntity $owner): self
    {
        $this->owner = $owner;
        return $this;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    /**
     * Reserved to certain people (« Projets », decision 5, 18/11): what is shared on the folders above stops here.
     * Its own people, and the owners of the folders above, still see it; so do its folders.
     */
    #[ORM\Column(type: Types::BOOLEAN, name: 'restricted', options: ['default' => false])]
    private bool $restricted = false;

    public function isRestricted(): bool
    {
        return $this->restricted;
    }

    public function restrict(bool $restricted): self
    {
        $this->restricted = $restricted;

        return $this;
    }

    public function setParent(?self $parent): self
    {
        $this->parent = $parent;
        return $this;
    }

    /**
     * The folders above this one, from the workspace root down to the
     * direct parent. A cycle stops the walk instead of looping.
     *
     * @return list<self>
     */
    public function getAncestors(): array
    {
        $ancestors = [];
        $seen = [(string) $this->id => true];
        for ($folder = $this->parent; $folder !== null; $folder = $folder->parent) {
            $key = (string) $folder->id;
            if (isset($seen[$key])) {
                break;
            }
            $seen[$key] = true;
            $ancestors[] = $folder;
        }

        return array_reverse($ancestors);
    }

    /**
     * The Projet this folder belongs to (lot 1 of « Projets », 18/11): the topmost project above it or itself, at
     * the top or in a team. Null for a team.
     */
    public function getRootProject(): ?self
    {
        foreach ([...$this->getAncestors(), $this] as $folder) {
            if ($folder->type === WorkFolderType::PROJECT) {
                return $folder;
            }
        }

        return null;
    }

    /** A Projet itself, not a folder inside one: at the top or in a team. */
    public function isProjet(): bool
    {
        return $this->type === WorkFolderType::PROJECT && $this->getRootProject() === $this;
    }

    public function getType(): WorkFolderType
    {
        return $this->type;
    }

    public function getStatus(): WorkFolderStatus
    {
        return $this->status;
    }

    public function setStatus(WorkFolderStatus $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = trim($name);
        return $this;
    }

    public function getSummary(): ?string
    {
        return $this->summary;
    }

    public function setSummary(?string $summary): self
    {
        $this->summary = $summary ? trim($summary) : null;
        return $this;
    }

    public function getClientWebsite(): ?string
    {
        return $this->clientWebsite;
    }

    public function setClientWebsite(?string $clientWebsite): self
    {
        $this->clientWebsite = $clientWebsite ? trim($clientWebsite) : null;
        return $this;
    }

    public function getClientIndustry(): ?string
    {
        return $this->clientIndustry;
    }

    public function setClientIndustry(?string $clientIndustry): self
    {
        $this->clientIndustry = $clientIndustry ? trim($clientIndustry) : null;
        return $this;
    }

    public function getClientPrimaryNeed(): ?string
    {
        return $this->clientPrimaryNeed;
    }

    public function setClientPrimaryNeed(?string $clientPrimaryNeed): self
    {
        $this->clientPrimaryNeed = $clientPrimaryNeed ? trim($clientPrimaryNeed) : null;
        return $this;
    }

    /** @return array<string,mixed> */
    public function getBrandKit(): array
    {
        $kit = $this->clientBrandKit ? json_decode($this->clientBrandKit, true) : null;
        return \WorkFolder\Domain\ValueObjects\WorkFolderBrandKit::normalize(is_array($kit) ? $kit : []);
    }

    public function setBrandKit(array $kit): self
    {
        $kit = \WorkFolder\Domain\ValueObjects\WorkFolderBrandKit::normalize($kit);
        $this->clientBrandKit = \WorkFolder\Domain\ValueObjects\WorkFolderBrandKit::isEmpty($kit) ? null : json_encode($kit, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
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

    /**
     * @return Traversable<self>
     */
    public function getChildren(): Traversable
    {
        return $this->children->getIterator();
    }

    /**
     * @return Traversable<WorkFolderItemEntity>
     */
    public function getItems(): Traversable
    {
        return $this->items->getIterator();
    }

    /**
     * @return Traversable<WorkFolderLinkEntity>
     */
    public function getLinks(): Traversable
    {
        return $this->links->getIterator();
    }

    /**
     * @return Traversable<WorkFolderWorkEntity>
     */
    public function getWorks(): Traversable
    {
        return $this->works->getIterator();
    }

    /**
     * @return Traversable<WorkFolderTaskEntity>
     */
    public function getTasks(): Traversable
    {
        return $this->tasks->getIterator();
    }

    #[ORM\PreUpdate]
    public function preUpdate(): void
    {
        $this->updatedAt = new DateTime();
    }
}
