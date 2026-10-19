<?php

declare(strict_types=1);

namespace Dataset\Domain\Entities;

use Access\Domain\Entities\Traits\TrashableResource;
use Ai\Domain\ValueObjects\Visibility;
use Billing\Domain\ValueObjects\CreditCount;
use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Dataset\Domain\ValueObjects\Title;
use DateTime;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[ORM\Entity]
#[ORM\Table(name: 'data_unit')]
#[ORM\HasLifecycleCallbacks]
#[ORM\InheritanceType('SINGLE_TABLE')]
#[ORM\DiscriminatorColumn(name: "discr", type: Types::STRING)]
#[ORM\DiscriminatorMap([
    'file' => FileUnitEntity::class,
    'link' => LinkUnitEntity::class,
])]
abstract class AbstractDataUnitEntity
{
    use TrashableResource;

    /** A unique numeric identifier of the entity. */
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Embedded(class: Title::class, columnPrefix: false)]
    private Title $title;

    #[ORM\Embedded(class: CreditCount::class, columnPrefix: 'used_credit_')]
    private CreditCount $cost;

    #[ORM\Column(type: Types::SMALLINT, enumType: Visibility::class, name: 'visibility', nullable: true)]
    private ?Visibility $visibility = Visibility::PRIVATE;

    /** Creation date and time of the entity */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    /**
     * Quand l'indexation sémantique a abouti — vecteur écrit, ou rien à
     * indexer. Vide veut dire que le fournisseur d'embeddings a refusé : la
     * source est là, la recherche ne la retrouvera pas, et l'indexation est
     * à refaire.
     */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'indexed_at', nullable: true)]
    private ?DateTimeInterface $indexedAt = null;

    /** The date and time when the entity was last modified. */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, name: 'updated_at', nullable: true)]
    private ?DateTimeInterface $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?WorkspaceEntity $workspace = null;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?UserEntity $user = null;

    public function __construct(?Id $id = null)
    {
        $this->id = $id ?? new Id();
        $this->title = new Title();
        $this->cost = new CreditCount(0);
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getCost(): CreditCount
    {
        return $this->cost;
    }

    public function setCost(CreditCount $cost): void
    {
        $this->cost = $cost;
    }

    public function getTitle(): Title
    {
        return $this->title;
    }

    public function setTitle(Title $title): void
    {
        $this->title = $title;
    }

    public function getVisibility(): Visibility
    {
        return $this->visibility;
    }

    public function setVisibility(Visibility $visibility): void
    {
        $this->visibility = $visibility;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }

    public function getIndexedAt(): ?DateTimeInterface
    {
        return $this->indexedAt;
    }

    public function isIndexed(): bool
    {
        return $this->indexedAt !== null;
    }

    public function markIndexed(): void
    {
        $this->indexedAt = new DateTime();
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

    public function getWorkspace(): ?WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    public function setOwner(
        WorkspaceEntity $workspace,
        UserEntity $user
    ): self {
        $this->workspace = $workspace;
        $this->user = $user;

        return $this;
    }
}
