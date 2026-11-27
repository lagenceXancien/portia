<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * One member's star on one library item (#451).
 *
 * Personal, unlike the pin (`is_pinned`), which belongs to the item and is the
 * same for the whole workspace: what this row says is seen by its member only,
 * and never changes anyone's Recents. The workspace is the item's, kept here so
 * that "my favorites in this workspace, newest first" is one index.
 */
#[ORM\Entity]
#[ORM\Table(name: 'library_item_favorite')]
#[ORM\UniqueConstraint(name: 'UNIQ_LIBRARY_ITEM_FAVORITE_USER_ITEM', columns: ['user_id', 'library_item_id'])]
#[ORM\Index(columns: ['user_id', 'workspace_id', 'created_at'], name: 'IDX_LIBRARY_ITEM_FAVORITE_FEED')]
#[ORM\Index(columns: ['library_item_id'], name: 'IDX_LIBRARY_ITEM_FAVORITE_ITEM')]
#[ORM\Index(columns: ['workspace_id'], name: 'IDX_LIBRARY_ITEM_FAVORITE_WORKSPACE')]
class LibraryItemFavoriteEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $identifier;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\ManyToOne(targetEntity: AbstractLibraryItemEntity::class)]
    #[ORM\JoinColumn(name: 'library_item_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private AbstractLibraryItemEntity $libraryItem;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, name: 'created_at')]
    private DateTimeInterface $createdAt;

    public function __construct(UserEntity $user, AbstractLibraryItemEntity $libraryItem)
    {
        $this->identifier = new Id();
        $this->user = $user;
        $this->libraryItem = $libraryItem;
        $this->workspace = $libraryItem->getWorkspace();
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->identifier;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getLibraryItem(): AbstractLibraryItemEntity
    {
        return $this->libraryItem;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
